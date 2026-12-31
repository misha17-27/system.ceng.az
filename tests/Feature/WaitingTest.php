<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Approval;
use App\Models\Change;
use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Project;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeTurn;
use App\Support\Labour\Accruing;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** What waits for the decision of one person, on top of the tasks. It names the same people as the notifications do. */
class WaitingTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    private EstimateLine $roof;

    private EstimateLine $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-29 10:00');
        $this->buildProject();
        [$this->roof, $this->other] = [$this->line('1', '400'), $this->line('1', '400', 'B02')];
    }

    /** That part of the page as it is written there, or nothing: a person who has nothing to decide does not see it at all. */
    private function part(User|string $who, string $query = ''): string
    {
        preg_match('#<section id="tesdiq".*?</section>#s', $this->switchTo($who)->get(route('tasks').$query)->assertOk()->getContent(), $found);

        return $found[0] ?? '';
    }

    /** @return list<string> everybody whose list says this */
    private function asked(string $what): array
    {
        $staff = array_filter($this->people, fn (User $person) => $person->refresh()->is_active && $person->seesTasks());

        return array_keys(array_filter($staff, fn (User $person) => str_contains($this->said($this->part($person)), $what)));
    }

    /** @return list<string> everybody who has been told about it and has not seen it yet */
    private function told(string $type): array
    {
        $known = Notice::where('type', $type)->whereNull('read_at')->pluck('notifiable_id')->all();

        return array_keys(array_filter($this->people, fn (User $person) => in_array($person->id, $known, true)));
    }

    private function handIn(Approval $question): Approval
    {
        $this->switchTo('buyer')->post(route('approvals.check', $question->id))->assertSessionHasNoErrors();

        return $question->refresh();
    }

    private function sentOffer(Project $tender): Offer
    {
        $offer = $this->draftOffer($tender);
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();

        return $offer->refresh();
    }

    /** What the estimate does not have, asked for by the foreman. */
    private function newMaterial(string $name, bool $send = true, ?EstimateLine $where = null): ExtraMaterial
    {
        $project = ($where ?? $this->roof)->estimate->project_id;
        $form = ['name' => $name, 'unit' => 'ədəd', 'site_id' => ($where ?? $this->roof)->site_id, 'extra_reason' => 'x', 'esas' => 'yox', 'quantity' => '5', 'needed_on' => today()->addDays(3)->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $project), $form)->assertSessionHasNoErrors();
        if ($send) {
            $this->post(route('requests.send', MaterialRequest::latest('id')->first()->id))->assertSessionHasNoErrors();
        }

        return ExtraMaterial::where('name', $name)->sole();
    }

    /** One of every kind waits. @return array{DailyReport, Approval, Transfer, Offer, ExtraMaterial} */
    private function everything(?Offer $offer = null): array
    {
        $offer ??= $this->sentOffer($this->tender());
        $this->bring($this->roof, '100', '12');

        return [
            $this->reported([[$this->roof, '10']]), $this->handIn($this->askCustomer($this->roof)), $this->give($this->roof, $this->other, '50', who: 'storekeeper'),
            $offer, $this->newMaterial('Bolt'),
        ];
    }

    public function test_everybody_reads_what_waits_for_their_own_decision(): void
    {
        [,,, $offer, $extra] = $this->everything();
        $title = $this->project->title();
        $this->assertSame("Sizin təsdiqinizi gözləyir Gündəlik hesabatlar: 1 Hesabat 29.12.2026, B01 Foreman, göndərib: 29.12.2026 10:00, {$title} "
            ."Sifarişçiyə göndəriləcək sorğular: 1 Kafel, Marazzi X-200 Təsdiq sorğusu № 1, Buyer, qərar üçün son tarix: 05.01.2027, {$title} "
            ."Binalar arası köçürmələr: 1 Dam örtüyü, 50 m², Bina B01 → Bina B02 Material köçürməsi № 1, Storekeeper, yazıb: 29.12.2026 10:00, {$title}", $this->said($this->part('manager')));
        $this->assertSame("Sizin təsdiqinizi gözləyir Qiymət təklifləri: 1 Qiymət təklifi, versiya 1 Estimator, göndərib: 29.12.2026 10:00, {$offer->project->title()}", $this->said($this->part('director')));
        $this->assertSame("Sizin təsdiqinizi gözləyir Smetadan kənar materiallar: 1 {$extra->code()} Bolt Foreman, yazıb: 29.12.2026 10:00, {$title}", $this->said($this->part('estimator')));
        foreach (['foreman', 'buyer', 'storekeeper', 'pricer', 'finance'] as $who) {
            $this->assertSame('', $this->part($who), $who);
        }

        // Whoever was told about it finds it there, and nobody else.
        foreach (['report' => 'Hesabat', 'approval_check' => 'Təsdiq sorğusu', 'transfer_ask' => 'Material köçürməsi', 'offer' => 'Qiymət təklifi', 'extra' => 'Bolt'] as $type => $words) {
            $this->assertSame($this->told($type), $this->asked($words), $type);
        }
    }

    public function test_every_row_leads_to_the_page_where_it_is_decided(): void
    {
        [$report, $question, $transfer, $offer, $extra] = $this->everything();
        $pages = [
            'manager' => [[route('reports.show', $report->id), route('reports.approve', $report->id)], [route('approvals.show', $question->id), route('approvals.send', $question->id)], [route('transfers.show', $transfer->id), route('transfers.confirm', $transfer->id)]],
            'director' => [[route('offers.show', $offer->id), route('offers.approve', $offer->id)]],
            'estimator' => [[route('stock.item', [$this->project->id, $extra->ref()]), route('extras.approve', $extra->id)]],
        ];
        foreach ($pages as $who => $rows) {
            preg_match_all('#<a class="row" href="([^"]+)"#', $this->part($who), $links);
            $this->assertSame(array_column($rows, 0), $links[1], $who);
            foreach ($rows as [$page, $button]) {
                $this->get($page)->assertOk()->assertSee("action=\"{$button}\"", false);
            }
        }
    }

    /** Begun by somebody, but not handed over yet. */
    public function test_a_draft_waits_for_nobody(): void
    {
        $this->fill($this->report(), [[$this->roof, '10']]);
        $this->askCustomer($this->roof);
        $this->draftOffer($this->tender());
        $this->newMaterial('Bolt', send: false);
        foreach (['director', 'manager', 'estimator'] as $who) {
            $this->assertSame('', $this->part($who), $who);
        }
    }

    public function test_what_is_decided_or_taken_back_goes_from_the_list(): void
    {
        [$report, $question, $transfer, $offer, $extra] = $this->everything();
        $reason = ['reason' => 'Səhv yazılıb'];

        // First everything is turned down, handed in again, and waits again.
        $this->switchTo('manager')->post(route('reports.back', $report->id), $reason)->assertSessionHasNoErrors();
        $this->post(route('approvals.back', $question->id), $reason)->assertSessionHasNoErrors();
        $this->post(route('transfers.refuse', $transfer->id), $reason)->assertSessionHasNoErrors();
        $this->switchTo('director')->post(route('offers.back', $offer->id), $reason)->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('requests.cancel', MaterialRequest::sole()->id), $reason)->assertSessionHasNoErrors();
        foreach (['director', 'manager', 'estimator'] as $who) {
            $this->assertSame('', $this->part($who), $who);
        }
        $this->switchTo('foreman')->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->handIn($question);
        $second = $this->give($this->roof, $this->other, '40', who: 'storekeeper');
        $this->switchTo('estimator')->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $this->newMaterial('Qayka');
        $this->assertSame([['manager'], ['manager'], ['manager'], ['director'], ['estimator'], []], array_map($this->asked(...), ['Hesabat 29.12.2026', 'Təsdiq sorğusu № 1', 'Material köçürməsi № 2', 'Qiymət təklifi, versiya 1', 'Qayka', 'Bolt']));

        // Then it is agreed to, except what its author withdraws.
        $this->approve($report)->assertSessionHasNoErrors();
        $this->represent('customer');
        $this->sendToCustomer($question);
        $this->switchTo('storekeeper')->post(route('transfers.withdraw', $second->id))->assertSessionHasNoErrors();
        $this->approveOffer($offer)->assertSessionHasNoErrors();
        $this->switchTo('estimator')->post(route('extras.approve', ExtraMaterial::where('name', 'Qayka')->sole()->id))->assertSessionHasNoErrors();
        $this->assertSame(['approved', 'sent', 'withdrawn', 'approved'], [$report->refresh()->status, $question->refresh()->status, $second->refresh()->status, $offer->refresh()->status]);
        foreach (['director', 'manager', 'estimator'] as $who) {
            $this->assertSame('', $this->part($who), $who);
        }
    }

    /** The same people as in Project::inCharge(): one who has left does not decide any more, and another manager decides alone. */
    public function test_where_a_project_has_no_manager_its_work_waits_for_the_director(): void
    {
        $kinds = ['Hesabat 29.12.2026', 'Təsdiq sorğusu № 1', 'Material köçürməsi № 1'];
        $offer = $this->sentOffer($this->tender());
        $this->people['manager']->forceFill(['is_active' => false])->save();
        $this->everything($offer);
        $this->assertSame([['director'], ['director'], ['director'], ['director'], ['estimator']], array_map($this->asked(...), [...$kinds, 'Qiymət təklifi, versiya 1', 'Bolt']));
        $this->assertSame([['director'], ['director'], ['director']], array_map($this->told(...), ['report', 'approval_check', 'transfer_ask']));

        // Somebody takes the place: from now on it is theirs, and that of the director no more.
        $this->people['second'] = $this->person('second', [Role::Manager]);
        $this->assertSame([['director'], ['director'], ['director']], array_map($this->asked(...), $kinds));
        $this->project->members()->attach($this->people['second']->id);
        $this->assertSame([['second'], ['second'], ['second']], array_map($this->asked(...), $kinds));
        $this->people['second']->setRoles([Role::Foreman->value]);
        $this->people['second']->unsetRelations();
        $this->people['manager']->forceFill(['is_active' => true])->save();
        $this->assertSame([['manager'], ['manager'], ['manager']], array_map($this->asked(...), $kinds));
    }

    /** Without an estimator the director is told about a new material, but cannot confirm it, and the list names only what the person can decide. */
    public function test_a_new_material_is_shown_only_to_whoever_may_confirm_it(): void
    {
        $this->project->members()->detach([$this->people['estimator']->id, $this->people['director']->id]);
        $this->newMaterial('Bolt');
        $this->assertSame([], $this->asked('Bolt'));
        $this->people['director']->setRoles([Role::Director->value, Role::Estimator->value]);
        $this->people['director']->unsetRelations();
        $this->assertSame(['director'], $this->asked('Bolt'));
        $this->project->members()->attach($this->people['estimator']->id);
        $this->assertSame(['estimator'], $this->asked('Bolt'));
    }

    public function test_nobody_is_asked_about_their_own_report_except_the_director(): void
    {
        $this->reported([[$this->roof, '10']], who: 'manager');
        $this->assertSame([['director'], ['director']], [$this->asked('Hesabat 29.12.2026, B01'), $this->told('report')]);

        // Another manager may approve it, and then the director is not needed.
        $this->people['second'] = $this->person('second', [Role::Manager]);
        $this->project->members()->attach($this->people['second']->id);
        $this->assertSame(['second'], $this->asked('Hesabat 29.12.2026, B01'));

        // The report of the director waits for a manager. Without one the director may approve it, and nobody else can.
        $this->reported([[$this->roof, '10']], daysAgo: 1, who: 'director');
        $this->assertSame(['manager', 'second'], $this->asked('Hesabat 28.12.2026, B01'));
        $this->project->members()->detach([$this->people['second']->id, $this->people['manager']->id]);
        $this->assertSame(['director'], $this->asked('Hesabat 28.12.2026, B01'));
        $report = DailyReport::whereDate('work_date', '2026-12-28')->sole();
        $this->approve($report, 'director')->assertSessionHasNoErrors();
        $this->assertSame('approved', $report->refresh()->status);
    }

    public function test_a_closed_project_and_that_of_others_ask_for_nothing(): void
    {
        $this->everything();
        $this->assertSame('', $this->part($this->person('stranger', [Role::Manager, Role::Estimator])));

        $words = ['Hesabat', 'Təsdiq sorğusu', 'Material köçürməsi', 'Bolt'];
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([[], [], [], []], array_map($this->asked(...), $words));
        $this->reopenProject()->assertSessionHasNoErrors();
        $this->assertSame($asked = [['manager'], ['manager'], ['manager'], ['estimator']], array_map($this->asked(...), $words));

        // What is handed over to the customer can still have papers that wait.
        Project::whereKey($this->project->id)->update(['status' => 'handed']);
        $this->assertSame($asked, array_map($this->asked(...), $words));
    }

    /** What a master has earned waits for whoever may confirm it: a stage that the foreman has marked for the manager, and what the manager writes himself for the director. Nobody reads a sum here. */
    public function test_an_accrual_waits_for_whoever_may_confirm_it(): void
    {
        $title = $this->project->title();
        $fence = $this->deal('Beton Servis', 'fixed', '900', more: ['title' => 'Hasar', 'starts_on' => '2026-12-01', 'lines' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        $gate = $this->deal('Rauf', 'fixed', '700', more: ['title' => 'Darvaza', 'starts_on' => '2026-12-01']);
        $lamps = $this->deal('Kənan', 'volume', '5', $this->roof, ['title' => 'Lampalar', 'unit' => 'nöqtə', 'quantity' => '120', 'starts_on' => '2026-12-01']);
        $finish = fn (string $who, int $number) => $this->switchTo($who)->post(route('deals.stage', [$fence->id, $fence->stages[$number]->id]), ['form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $finish('foreman', 0);
        $marked = Accrual::sole();
        $this->assertSame("Sizin təsdiqinizi gözləyir Ustaların və texnikanın haqqı: 1 Beton Servis, Hasar, mərhələ: Dirəklər {$marked->title()}, Foreman, yazıb: 29.12.2026 10:00, {$title}", $this->said($this->part('manager')));
        $finish('manager', 1);
        $stage = Accrual::whereKeyNot($marked->id)->sole();
        $whole = $this->accrue($gate);
        $points = $this->accrue($lamps, '60');
        $this->assertSame("Sizin təsdiqinizi gözləyir Ustaların və texnikanın haqqı: 3 Beton Servis, Hasar, mərhələ: Qapı {$stage->title()}, Manager, yazıb: 29.12.2026 10:00, {$title} "
            ."Rauf, Darvaza, bütün iş {$whole->title()}, Manager, yazıb: 29.12.2026 10:00, {$title} Kənan, Lampalar (B01-001), 60 nöqtə {$points->title()}, Manager, yazıb: 29.12.2026 10:00, {$title}", $this->said($this->part('director')));
        $kinds = ['mərhələ: Dirəklər', 'mərhələ: Qapı', 'Darvaza', 'Lampalar'];
        $this->assertSame([['manager'], ['director'], ['director'], ['director']], array_map($this->asked(...), $kinds));

        // The row leads to the page with the button, and exactly these people have it there.
        preg_match_all('#<a class="row" href="([^"]+)"#', $this->part('director'), $links);
        $this->assertSame(array_map(fn (int $id) => route('accruals.show', $id), [$stage->id, $whole->id, $points->id]), $links[1]);
        foreach (['manager' => [$marked], 'director' => [$marked, $stage, $whole, $points]] as $who => $theirs) {
            foreach (Accrual::all() as $accrual) {
                $page = $this->switchTo($who)->get(route('accruals.show', $accrual->id))->assertOk();
                $this->assertSame(in_array($accrual->id, array_column($theirs, 'id'), true), str_contains($page->getContent(), 'action="'.route('accruals.confirm', $accrual->id).'"'), "{$who}: {$accrual->id}");
            }
        }

        // What is decided, refused or taken back goes from the list.
        $this->switchTo('manager')->post(route('accruals.confirm', $marked->id), ['version' => $this->versionOf(route('accruals.show', $marked->id))])->assertSessionHas('success');
        $this->assertSame('', $this->part('manager'));
        $this->switchTo('director')->post(route('accruals.refuse', $whole->id), ['reason' => 'Darvaza hələ asılmayıb'])->assertSessionHas('success');
        $this->switchTo('manager')->post(route('accruals.withdraw', $points->id))->assertSessionHas('success');
        $this->assertSame([[], ['director'], [], []], array_map($this->asked(...), $kinds));

        // Another manager decides about what this one has written, and then the director is not needed.
        $this->people['second'] = $this->person('second', [Role::Manager]);
        $this->project->members()->attach($this->people['second']->id);
        $this->assertSame(['second'], $this->asked('mərhələ: Qapı'));
        // In a project without a manager the director decides about everything, and in a closed one nobody does.
        $this->project->members()->detach([$this->people['second']->id, $this->people['manager']->id]);
        $this->assertSame(['director'], $this->asked('mərhələ: Qapı'));
        Project::whereKey($this->project->id)->update(['status' => 'closed']);
        $this->assertSame([], $this->asked('mərhələ: Qapı'));
    }

    public function test_an_offer_waits_only_while_the_tender_is_not_decided(): void
    {
        $offer = $this->sentOffer($tender = $this->tender());
        $this->people['partner'] = $this->person('partner', [Role::Director]);
        $this->assertSame(['director', 'partner'], $this->asked('Qiymət təklifi, versiya 1'));
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'decided_on' => today()->format('Y-m-d'), 'reason' => 'Qiymət baha idi'])->assertSessionHasNoErrors();
        $this->assertSame('sent', $offer->refresh()->status);
        $this->assertSame([], $this->asked('Qiymət təklifi, versiya 1'));
    }

    /** One row for a project and a month until every salary of it is confirmed. Whoever has left is paid at once, everybody else when the month is over. Nobody reads a sum here. */
    public function test_a_month_that_is_over_waits_for_whoever_confirms_the_salaries(): void
    {
        $title = $this->project->title();
        $vaqif = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-11-16']);
        $rauf = $this->deal('Rauf', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->deal('Kamran', 'fixed', '900', $this->roof, ['starts_on' => '2026-10-01']);
        $this->mark($rauf, '2026-12-21', '2026-12-22');
        $november = "Noyabr 2026, 1 nəfər Vaqif, {$title}";
        $this->assertSame("Sizin təsdiqinizi gözləyir Maaşlar: 1 {$november}", $this->said($this->part('manager')));
        $this->leave($rauf, '2026-12-22')->assertSessionHasNoErrors();
        $this->assertSame("Sizin təsdiqinizi gözləyir Maaşlar: 2 {$november} Dekabr 2026, 1 nəfər Rauf, {$title}", $this->said($this->part('manager')));
        $this->travelTo('2027-01-04 10:00');
        $this->assertSame("Sizin təsdiqinizi gözləyir Maaşlar: 2 {$november} Dekabr 2026, 2 nəfər Vaqif; Rauf, {$title}", $this->said($this->part('manager')));

        // The same people are told of it, and nobody else.
        $this->assertSame([['manager'], ['manager'], ['manager']], [$this->asked('Noyabr 2026'), $this->asked('Dekabr 2026'), $this->told('salary')]);
        $this->people['manager']->forceFill(['is_active' => false])->save();
        $this->assertSame(['director'], $this->asked('Dekabr 2026'));
        $this->people['manager']->forceFill(['is_active' => true])->save();

        // One month is confirmed, the other one is still there.
        $this->confirmSalaries('2026-11-01', unmarkedWorked: true);
        $this->assertSame([[], ['manager']], [$this->asked('Noyabr 2026'), $this->asked('Dekabr 2026')]);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame('', $this->part('manager'));
        // Another man of the same name is another man, and whoever has two terms in one month is one.
        $this->deal($this->performer('Rauf'), 'month', '900', more: ['starts_on' => '2026-12-01']);
        $this->leave($this->deal($rauf->performer, 'month', '800', more: ['starts_on' => '2026-12-24']), '2026-12-25')->assertSessionHasNoErrors();
        $this->deal($rauf->performer, 'month', '850', more: ['starts_on' => '2026-12-28']);
        $this->assertSame(['manager'], $this->asked('Dekabr 2026, 2 nəfər Rauf; Rauf'));
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame('', $this->part('manager'));
        // In a closed project nobody can confirm anything any more, so nobody is asked.
        app(Accruing::class)->cancel(Accrual::where('deal_id', $vaqif->id)->latest('id')->first(), $this->people['manager'], 'Yanlış ay');
        $this->assertSame(['manager'], $this->asked('Dekabr 2026, 1 nəfər Vaqif'));
        Project::whereKey($this->project->id)->update(['status' => 'closed']);
        $this->assertSame([], $this->asked('Dekabr 2026'));
    }

    /** The first months of all projects come first, and the page asks as often about many as about few. */
    public function test_of_many_months_the_oldest_twenty_are_shown(): void
    {
        $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2025-05-01']);
        $second = $this->makeProject('Körpü');
        $second->members()->attach(array_column($this->people, 'id'));
        $this->deal('Rauf', 'month', '1200', more: ['starts_on' => '2026-11-01'], project: $second);
        $page = $this->said($this->part('manager'));
        $this->assertStringContainsString("Maaşlar: 20 May 2025, 1 nəfər Vaqif, {$this->project->title()} İyun 2025", $page);
        $this->assertStringEndsWith("Noyabr 2026, 1 nəfər Vaqif, {$this->project->title()} Noyabr 2026, 1 nəfər Rauf, {$second->title()}", $page);
        DB::enableQueryLog();
        $this->part('manager');
        $before = count(DB::getQueryLog());
        foreach (['Elşən', 'Samir', 'Orxan', 'Tural', 'Vüqar', 'Zaur'] as $name) {
            $this->deal($name, 'month', '1300', more: ['starts_on' => '2025-04-01'], project: $second);
        }
        $this->part('manager');
        DB::flushQueryLog();
        $page = $this->said($this->part('manager'));
        $this->assertCount($before, DB::getQueryLog());
        // April of the second project, then May of both, and so on.
        $this->assertStringContainsString("Maaşlar: 39 Aprel 2025, 6 nəfər Elşən; Samir; Orxan; Tural; Vüqar və daha 1, {$second->title()} May 2025, 1 nəfər Vaqif, {$this->project->title()} May 2025, 6 nəfər", $page);
        $this->assertStringEndsWith('Cəmi 39, burada ilk 20-si göstərilir. Qərar verdikcə qalanları da görünəcək.', $page);
        $this->assertSame(20, substr_count($page, ' nəfər '));
        $this->assertStringContainsString('Maaşlar: 19 May 2025', $this->said($this->part('manager', "?layihe={$this->project->id}")));
    }

    public function test_of_many_the_twenty_that_wait_longest_are_shown_with_the_whole_number(): void
    {
        $report = fn (int $daysAgo): DailyReport => DailyReport::forceCreate([
            'project_id' => $this->project->id, 'site_id' => $this->roof->site_id, 'user_id' => $this->people['foreman']->id, 'work_date' => today()->subDays($daysAgo), 'weather' => 'clear', 'workers' => 5,
            'status' => 'sent', 'sent_at' => now()->subDays($daysAgo), 'form_key' => $this->key(),
        ]);
        // Written in the wrong order: what counts is the day on which it was sent.
        array_map($report, range(1, 20));
        $page = $this->said($this->part('manager'));
        $this->assertStringContainsString('Gündəlik hesabatlar: 20 Hesabat 09.12.2026, B01', $page);
        $this->assertStringNotContainsString('göstərilir', $page);

        DB::enableQueryLog();
        $this->part('manager');
        $before = count(DB::getQueryLog());
        array_map($report, range(21, 23));
        DB::flushQueryLog();
        $page = $this->said($this->part('manager'));
        $this->assertCount($before, DB::getQueryLog());
        $this->assertSame(20, substr_count($page, 'Hesabat '));
        $this->assertMatchesRegularExpression('/^Sizin təsdiqinizi gözləyir Gündəlik hesabatlar: 23 Hesabat 06\.12\.2026, B01 .*Hesabat 25\.12\.2026, B01 [^№]* Cəmi 23, burada ilk 20-si göstərilir\. Qərar verdikcə qalanları da görünəcək\.$/u', $page);

        // One is decided, the next one comes up.
        $this->approve(DailyReport::whereDate('work_date', '2026-12-06')->sole())->assertSessionHasNoErrors();
        $page = $this->said($this->part('manager'));
        $this->assertStringContainsString('Gündəlik hesabatlar: 22 Hesabat 07.12.2026, B01', $page);
        $this->assertStringContainsString('Hesabat 26.12.2026, B01', $page);
    }

    public function test_more_of_every_kind_does_not_ask_the_database_more_often(): void
    {
        $counts = function (): array {
            foreach (['manager', 'director', 'estimator'] as $who) {
                // What a new day brings up to date is asked about only with the first page.
                $this->part($who);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->get(route('tasks'))->assertOk();
                $asked[$who] = count(DB::getQueryLog());
            }

            return $asked;
        };
        $this->everything();
        $few = $counts();
        $this->reported([[$this->roof, '5']], daysAgo: 1);
        $this->handIn($this->askCustomer($this->other));
        $this->give($this->roof, $this->line('1', '400', 'B03'), '10', who: 'storekeeper');
        $this->sentOffer($this->tender(['name' => 'Körpü']));
        $this->newMaterial('Qayka');
        $this->assertSame($few, $counts());
        $this->assertSame([2, 2, 2, 2, 2], array_map(fn (string $kind) => (int) Str::between($this->said($this->part('manager')).$this->said($this->part('director')).$this->said($this->part('estimator')), "{$kind}: ", ' '), ['Gündəlik hesabatlar', 'Sifarişçiyə göndəriləcək sorğular', 'Binalar arası köçürmələr', 'Qiymət təklifləri', 'Smetadan kənar materiallar']));
    }

    public function test_one_project_can_be_chosen_here_too(): void
    {
        [$first, $second] = [$this->project, $this->makeProject('Körpü')];
        $second->members()->attach(array_column($this->people, 'id'));
        $bridge = $this->line('1', '100', project: $second);
        $this->reported([[$this->roof, '10']]);
        $this->sentOffer($this->tender());
        $this->project = $second;
        $this->reported([[$bridge, '10']], daysAgo: 1);
        $this->newMaterial('Bolt', where: $bridge);

        $this->assertStringContainsString('Gündəlik hesabatlar: 2 Hesabat 29.12.2026', $this->said($this->part('manager')));
        $of = fn (string $who, Project $project) => $this->said($this->part($who, "?layihe={$project->id}"));
        $this->assertStringContainsString("Gündəlik hesabatlar: 1 Hesabat 29.12.2026, B01 Foreman, göndərib: 29.12.2026 10:00, {$first->title()}", $of('manager', $first));
        $this->assertStringContainsString("Gündəlik hesabatlar: 1 Hesabat 28.12.2026, B01 Foreman, göndərib: 29.12.2026 10:00, {$second->title()}", $of('manager', $second));
        $this->assertSame(['', ''], [$of('estimator', $first), $of('director', $first)]);
        $this->assertStringContainsString('Bolt', $of('estimator', $second));
    }

    // ---- step 21: requests to change the contract

    /** @return list<string> everybody who has to go on with this request, by the page of the request itself */
    private function next(Change $change): array
    {
        $turn = fn (User $person) => new ChangeTurn(new ChangeCheck($change->refresh()->unsetRelations()), $person->unsetRelations());

        return array_keys(array_filter($this->people, fn (User $person) => $person->refresh()->is_active && $person->seesChanges() && $turn($person)->role && $person->hasRole($turn($person)->role)
            && ($person->isDirector() || $this->project->members()->whereKey($person->id)->exists())));
    }

    /** From the site to the estimator, to the manager, to the director, to the customer and back again. */
    public function test_a_request_to_change_the_contract_waits_for_whoever_has_the_next_step(): void
    {
        $this->signed();
        $this->mayAgree('customer');
        $change = $this->changeAsked();
        $row = fn (string $step) => "Sizin təsdiqinizi gözləyir Müqavilə dəyişiklikləri: 1 Sifarişçi ikinci mərtəbədə daha 40 m² istəyir Dəyişiklik № 1, {$step}, Foreman, yazıb: 29.12.2026 10:00, {$this->project->title()}";
        $waits = function (array $people, string $step) use ($change, $row): void {
            $this->assertSame([$people, $people], [$this->asked('Dəyişiklik № 1'), $this->next($change)], $step);
            foreach ($people as $who) {
                $this->assertSame($row($step), $this->said($this->part($who)), $who);
                $this->assertStringContainsString('href="'.route('changes.show', $change->id).'"', $this->part($who));
            }
        };
        $waits(['estimator'], 'hesablanmalıdır');
        $this->changeRow($change, $this->roof, '40');
        $waits(['estimator'], 'hesablanmalıdır');
        $this->changeCounted($change);
        $waits(['manager'], 'hesab hazırdır');
        $this->changeForwarded($change);
        $waits(['director'], 'qərar gözlənilir');
        $sheet = $this->changeSent($change->refresh());
        $waits([], 'the customer');
        $this->changeAnswered($sheet, 'no', 'Bahadır');
        $waits(['director'], 'qərar gözlənilir');
        $this->changesBy('director')->giveBack($change->refresh(), $this->people['director'], 'Qiyməti azaldın');
        $waits(['estimator'], 'yenidən hesablanmalıdır');
        $this->changeCounted($change);
        $this->changeApproved($this->changeForwarded($change));
        $waits([], 'in force');
    }

    /** Nobody stands in for an estimator, and the director does for a manager. */
    public function test_a_smaller_team_has_fewer_steps_to_wait_for(): void
    {
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $this->roof, '40');
        $is = fn (array $expected) => $this->assertSame([$expected, $expected], [$this->asked('Dəyişiklik № 1'), $this->next($change)]);
        $is(['estimator']);
        // Somebody who has left counts nothing any more.
        $this->people['estimator']->forceFill(['is_active' => false])->save();
        $is(['manager']);
        $this->project->members()->detach($this->people['manager']->id);
        $is(['director']);
        // An estimator of another project has nothing to do with it.
        $this->people['guest'] = $this->person('guest', [Role::Estimator]);
        $is(['director']);
        $this->project->members()->attach($this->people['guest']->id);
        $is(['guest']);
        $this->changeCounted($change, 'guest');
        $is(['director']);
        // One person with both roles has both steps, and reads it once.
        $this->people['both'] = $this->person('both', [Role::Manager, Role::Estimator]);
        $this->project->members()->attach($this->people['both']->id);
        $is(['both']);
        $this->assertSame(1, substr_count($this->part('both'), 'class="row"'));
        $change->refresh()->forceFill(['counted_at' => null])->save();
        $is(['guest', 'both']);
    }

    /** What the schedule asks for are the days, and these are for the manager to write. */
    public function test_a_request_from_the_schedule_waits_for_the_manager(): void
    {
        $this->signed();
        $change = $this->changeAsked(['what' => 'Qrafik müqavilədən gec bitir'], 'manager');
        $change->forceFill(['source' => 'schedule'])->save();
        $this->assertSame([['manager'], ['manager']], [$this->asked('Dəyişiklik № 1'), $this->next($change)]);
        $this->people['manager']->forceFill(['is_active' => false])->save();
        $this->assertSame([['director'], ['director']], [$this->asked('Dəyişiklik № 1'), $this->next($change)]);
        $this->people['manager']->forceFill(['is_active' => true])->save();
        $this->changeDays($change, 3);
        $this->assertSame([['manager'], ['manager']], [$this->asked('Dəyişiklik № 1'), $this->next($change)]);
        // As soon as there is something to count, it is counted like every other.
        $this->changesBy('manager')->setDays($change, $this->people['manager'], 0, null, [], fn () => null);
        $this->changeRow($change->refresh(), $this->roof, '40');
        $this->assertSame([['estimator'], ['estimator']], [$this->asked('Dəyişiklik № 1'), $this->next($change)]);
        // A list of requests may ask it too, although it has not read their rows.
        $this->changeAsked(['what' => 'Yenə gecikir'], 'manager')->forceFill(['source' => 'schedule'])->save();
        $this->assertSame([Role::Estimator, Role::Manager], Change::with('project')->orderBy('number')->get()->map(fn (Change $change) => $change->turn())->all());
    }

    public function test_a_request_that_is_over_or_of_others_waits_for_nobody(): void
    {
        $this->signed();
        [$first, $second] = [$this->changeAsked(), $this->changeAsked()];
        $this->assertSame('', $this->part($this->person('stranger', [Role::Manager, Role::Estimator])));
        $this->assertStringContainsString('Müqavilə dəyişiklikləri: 2 ', $this->said($this->part('estimator')));
        $this->changesBy('foreman')->withdraw($first, $this->people['foreman'], 'Lazım deyil');
        $this->assertSame([[], ['estimator']], [$this->asked('Dəyişiklik № 1'), $this->asked('Dəyişiklik № 2')]);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame(['withdrawn', []], [$second->refresh()->status, $this->asked('Dəyişiklik № 2')]);
        // What waits in one project only.
        $other = $this->makeProject('Körpü');
        $other->members()->attach(array_column($this->people, 'id'));
        $this->line('1', '100', project: $other);
        $this->signed(project: $other);
        $this->changeAsked(project: $other);
        $this->assertSame(['', 1], [$this->part('estimator', "?layihe={$this->project->id}"), substr_count($this->part('estimator', "?layihe={$other->id}"), 'Dəyişiklik № 1')]);
    }

    public function test_many_requests_are_asked_about_once(): void
    {
        $this->signed();
        $counts = function (): array {
            foreach (['manager', 'director', 'estimator'] as $who) {
                $this->part($who);
                DB::flushQueryLog();
                DB::enableQueryLog();
                $this->get(route('tasks'))->assertOk();
                $asked[$who] = count(DB::getQueryLog());
            }

            return $asked;
        };
        // For each of the three there is one, and then there are two.
        $some = function (): void {
            $this->changeAsked();
            $this->changeCounted($this->changeRow($this->changeAsked(), $this->roof, '1'));
            $this->changeForwarded($this->changeRow($this->changeAsked(), $this->other, '1'));
        };
        $some();
        $few = $counts();
        $some();
        $this->assertSame($few, $counts());
        foreach (['manager', 'director', 'estimator'] as $who) {
            $this->assertStringContainsString('Müqavilə dəyişiklikləri: 2 ', $this->said($this->part($who)), $who);
        }
    }

    // ---- step 18: installation and the masters

    /** A supplier has sold the installation of what a master is paid for: whoever answers "Eyni işdir?" finds it here until he has. */
    public function test_the_installation_in_an_invoice_and_the_work_of_a_master(): void
    {
        $deal = $this->deal('Elşən', 'volume', '5', $this->roof);
        $row = $this->invoice([[$this->roof, '100', '9']])->lines()->sole();
        $draft = $this->invoice([[$this->roof, '10', '9']], ['total' => '120'], post: false);
        $this->addMontage($draft, $this->roof, '10', '3');
        $words = 'Təchizatçının montajı: 1 Elşən, Dam örtüyü (B01-001) Eyni işdir? Bu işin montajı təchizatçının invoysunda da var, '.$this->project->title();
        $this->assertSame([], $this->asked('Eyni işdir?'));
        $this->divide($row, null)->assertSessionHasNoErrors();
        $this->assertSame(['manager'], $this->asked($words));
        $this->assertStringContainsString('href="'.route('deals.show', $deal->id).'#montaj"', $this->part('manager'));
        // Two invoices about his work are still one page.
        $this->switchTo('finance')->postInvoice($draft)->assertSessionHas('success');
        $this->assertSame(['manager'], $this->asked($words));
        $this->sameWork($deal, $row, 'other')->assertSessionHasNoErrors();
        $this->assertSame(['manager'], $this->asked($words));
        $this->sameWork($deal, $draft->lines()->where('is_labour', true)->sole(), 'same')->assertSessionHasNoErrors();
        $this->assertSame([], $this->asked('Eyni işdir?'));
        // Another one with terms on this line is asked about on his own page.
        $this->deal('Rauf', 'fixed', '900', $this->roof);
        $this->assertSame([[], ['manager']], [$this->asked('Elşən'), $this->asked('Rauf')]);
        foreach ([$row->invoice_id, $draft->id] as $id) {
            $this->switchTo('finance')->post(route('invoices.cancel', $id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        }
        $this->assertSame([], $this->asked('Eyni işdir?'));
    }
}
