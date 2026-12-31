<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Approval;
use App\Models\DailyReport;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\MaterialRequest;
use App\Models\Notice;
use App\Models\Offer;
use App\Models\Project;
use App\Models\Transfer;
use App\Models\User;
use App\Support\Labour\Accruing;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\BuildsProject;
use Tests\TestCase;

/** What waits for the decision of one person, on top of the tasks. It names the same people as the notifications do. */
class WaitingTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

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
}
