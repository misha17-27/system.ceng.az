<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Project;
use App\Support\Control\Waiting;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use App\Support\Labour\Labour;
use App\Support\Labour\Undone;
use App\Support\Money\ProjectMoney;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** "Nə etmək lazımdır": what nobody has written or decided yet about the masters. The block on their page, the reasons beside "natamam" and the question before closing a project say the same. */
class LabourUndoneTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private EstimateLine $plaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-21 10:00');
        $this->buildProject();
        $this->plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
    }

    /** @return list<string> all of it, whoever can put it right */
    private function undone(?Project $project = null): array
    {
        return Undone::of(($project ?? $this->project)->fresh())->map(fn (Undone $one) => "{$one->kind}: {$one->name} | {$one->hint}")->all();
    }

    /** The block on the page of the masters, as this person reads it. Null if there is none. */
    private function toDo(string $who): ?string
    {
        $parts = explode('<section id="ne-etmeli"', $this->switchTo($who)->get(route('deals', $this->project->id))->assertOk()->getContent(), 2);

        return isset($parts[1]) ? $this->said('<section'.explode('</section>', $parts[1], 2)[0]) : null;
    }

    /** What stands under "Natamam hesab, çünki:" on a page. Null if the sum is whole. */
    private function why(string $url, string $who = 'director'): ?string
    {
        $parts = explode('Natamam hesab, çünki:', $this->switchTo($who)->get($url)->assertOk()->getContent(), 2);

        // Every tag was taken for a space, also the one before a comma.
        return isset($parts[1]) ? preg_replace('/ (?=[;.,])/', '', $this->said(explode('</ul>', $parts[1], 2)[0])) : null;
    }

    private function isPart(): bool
    {
        return (new ProjectMoney($this->project->fresh()))->isPart();
    }

    /** Writes terms anew that are written already, as the form does it. */
    private function rewrite(Deal $deal, array $terms, string $who = 'director'): void
    {
        $this->switchTo($who);
        app(Deals::class)->update($deal->refresh(), $this->people[$who], $terms, fn () => null);
    }

    /** The report was approved, and then somebody noticed that it was less. */
    private function correct(DailyReport $report, string $quantity): void
    {
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $copy = DailyReport::where('corrects_id', $report->id)->sole();
        $copy->works()->sole()->forceFill(['quantity' => $quantity])->save();
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        $this->approve($copy->refresh())->assertSessionHasNoErrors();
    }

    /** The foreman writes Elşən at the gate, the manager his terms, and the finance man the price. Each of them is asked only for his own part. */
    public function test_somebody_from_the_gate(): void
    {
        $this->assertSame([[], null, false], [$this->undone(), $this->toDo('director'), $this->isPart()]);
        $deal = $this->arrived('Elşən', '2026-12-18');
        $this->assertSame([['terms: Elşən | 18.12.2026 tarixindən'], true], [$this->undone(), $this->isPart()]);
        // The manager has no box for the price, so he is not asked for it.
        foreach (['manager' => '', 'director' => ' və qiymətini'] as $who => $price) {
            $this->assertSame("Nə etmək lazımdır Şərtlər yazılmayıb: 1 Haqqının necə hesablandığını{$price} yazın. Elşən 18.12.2026 tarixindən", $this->toDo($who));
            $this->get(route('deals', $this->project->id))->assertSee('<a class="row" href="'.route('deals.edit', $deal->id).'">', false);
        }
        $this->assertSame([null, null, null], array_map($this->toDo(...), ['foreman', 'estimator', 'finance']));
        // Without the right to see prices the manager does not write them either.
        $this->rewrite($deal, ['kind' => 'day', 'starts_on' => '2026-12-18', 'responsible_id' => null], 'manager');
        $this->assertSame(['wage_price: Elşən, Günlük | 18.12.2026 tarixindən'], $this->undone());
        $this->assertNull($this->toDo('manager'));
        foreach (['finance', 'director'] as $who) {
            $this->assertSame('Nə etmək lazımdır Qiymət yazılmayıb: 1 Razılaşdığınız qiyməti yazın. O vaxta qədər məbləğ məlum deyil. Elşən, Günlük 18.12.2026 tarixindən', $this->toDo($who));
            $this->get(route('deals', $this->project->id))->assertSee('<a class="row" href="'.route('deals.show', $deal->id).'#qiymet">', false);
        }
        $this->price($deal, '35', '2026-12-18', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame([[], null, false], [$this->undone(), $this->toDo('director'), $this->isPart()]);
        // Machines of our own cost nothing, and terms that have not begun yet have time.
        $this->deal('Rauf', 'volume', line: $this->plaster, more: ['starts_on' => '2026-12-25'], who: 'manager');
        $this->assertSame([], $this->undone());
        $this->travelTo('2026-12-25 10:00');
        $this->assertSame(['wage_price: Rauf, Suvaq (B01-001) | 25.12.2026 tarixindən'], $this->undone());
    }

    /** The whole sum is known. Then the manager writes other stages, one of them is finished, and nobody has said yet what it costs. */
    public function test_a_stage_that_has_no_sum(): void
    {
        $terms = ['title' => 'Darvaza', 'starts_on' => '2026-12-14', 'responsible_id' => null];
        $deal = $this->deal('Beton Servis', 'fixed', '900', more: ['title' => 'Darvaza', 'starts_on' => '2026-12-14', 'lines' => [['name' => 'Dirək', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        $this->rewrite($deal, ['kind' => 'fixed', ...$terms, 'stages' => [['name' => 'Dirək'], ['name' => 'Rəng']]], 'manager');
        $this->assertSame([[], false], [$this->undone(), $this->isPart()]);
        app(Accruing::class)->finishStage($deal->stages()->where('name', 'Rəng')->sole(), $this->people['director'], $this->key());
        $this->assertSame([['wage_price: Beton Servis, Darvaza | bəzi hesablamaların məbləği məlum deyil'], true], [$this->undone(), $this->isPart()]);
        $this->price($deal, '900', more: ['lines' => $deal->stages()->orderBy('position')->pluck('id')->combine([['amount' => '400'], ['amount' => '500']])->all()])->assertSessionHasNoErrors();
        $this->assertSame([[], false, '500.00'], [$this->undone(), $this->isPart(), $this->owed($deal)[0]]);
    }

    /** 180 m² are accepted and nobody was asked who did them. 100 are accrued, and the other 80 were paid for long ago. */
    public function test_accepted_work_that_nobody_is_paid_for(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-14']);
        $partner = $this->deal('Rauf', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-14', 'job' => (string) $deal->id]);
        $this->accepted($this->plaster, '180', daysAgo: 1);
        $this->assertSame([['left: 180 m², Suvaq (B01-001) | Elşən, Rauf'], true], [$this->undone(), $this->isPart()]);
        $this->assertSame('Nə etmək lazımdır İş haqqı hesablanmayıb: 1 İş qəbul edilib, amma haqqı heç kimə yazılmayıb. Ustaya hesablayın və ya öz işçilərinizin gördüyünü yazın. 180 m², Suvaq (B01-001) Elşən, Rauf', $this->toDo('manager'));
        $this->get(route('deals', $this->project->id))->assertSee('<a class="row" href="'.route('deals.show', $deal->id).'">', false);
        $this->assertNull($this->toDo('finance'));
        // Whoever has left is not the one to ask.
        $this->leave($deal, '2026-12-20')->assertSessionHasNoErrors();
        $this->switchTo('manager')->get(route('deals', $this->project->id))->assertSee('<a class="row" href="'.route('deals.show', $partner->id).'">', false);
        $this->accrue($partner, '100');
        $this->assertSame(['left: 80 m², Suvaq (B01-001) | Elşən, Rauf'], $this->undone());
        $this->rewrite($partner, [...$partner->only(['kind', 'estimate_line_id', 'unit', 'quantity', 'responsible_id']), 'starts_on' => '2026-12-14', 'settled_quantity' => '80']);
        $this->assertSame([[], false], [$this->undone(), $this->isPart()]);
    }

    /** Whoever has left is paid at once, everybody else when the month is over. A month is one row, whoever is in it. */
    public function test_months_that_nobody_has_confirmed(): void
    {
        $this->travelTo('2026-11-10 10:00');
        $vaqif = $this->deal('Vaqif', 'month', '1500');
        $rauf = $this->deal('Rauf', 'day', '35');
        $this->mark($rauf, '2026-11-10', '2026-11-12');
        $this->mark($vaqif, '2026-11-10', '2026-11-12');
        $this->travelTo('2026-11-13 10:00');
        $this->assertSame([], $this->undone());
        $this->leave($rauf, '2026-11-12')->assertSessionHasNoErrors();
        $this->assertSame([['salary: Noyabr 2026 | 1 nəfər: Rauf'], true], [$this->undone(), $this->isPart()]);
        $this->travelTo('2027-01-04 10:00');
        $this->assertSame(['salary: Noyabr 2026 | 2 nəfər: Vaqif; Rauf', 'salary: Dekabr 2026 | 1 nəfər: Vaqif'], $this->undone());
        $this->assertSame('Nə etmək lazımdır Ay təsdiqlənməyib: 2 Günləri yoxlayın və ayı təsdiqləyin. Noyabr 2026 2 nəfər: Vaqif; Rauf Dekabr 2026 1 nəfər: Vaqif', $this->toDo('manager'));
        $this->assertSame([null, null], [$this->toDo('finance'), $this->toDo('foreman')]);
        $this->confirmSalaries('2026-11-01', unmarkedWorked: true);
        $this->assertSame(['salary: Dekabr 2026 | 1 nəfər: Vaqif'], $this->undone());
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame([[], false], [$this->undone(), $this->isPart()]);
        // Another man of the same name is another man, and whoever has two terms in one month is one.
        $this->deal($this->performer('Rauf'), 'month', '900', more: ['starts_on' => '2026-12-01']);
        $this->leave($this->deal($rauf->performer, 'month', '800', more: ['starts_on' => '2026-12-01']), '2026-12-10')->assertSessionHasNoErrors();
        $this->deal($rauf->performer, 'month', '850', more: ['starts_on' => '2026-12-11']);
        $this->assertSame(['salary: Dekabr 2026 | 2 nəfər: Rauf; Rauf'], $this->undone());
    }

    /** 900 for the gate were written by the manager. He does not decide about it himself, somebody else does. */
    public function test_what_waits_for_a_decision(): void
    {
        $second = $this->person('second', [Role::Manager]);
        $this->project->members()->attach($second);
        $this->people['second'] = $second;
        $deal = $this->deal('Rauf', 'fixed', '900', more: ['title' => 'Darvaza']);
        $accrual = $this->accrue($deal);
        $this->assertSame([['accrual: Rauf, Darvaza | 21.12.2026, yazıb: Manager'], true], [$this->undone(), $this->isPart()]);
        $this->assertNull($this->toDo('manager'));
        foreach (['second', 'director'] as $who) {
            $this->assertSame('Nə etmək lazımdır Hesablama təsdiq gözləyir: 1 Yoxlayın və təsdiqləyin. Düz deyilsə, səbəbini yazıb rədd edin. Rauf, Darvaza 21.12.2026, yazıb: Manager', $this->toDo($who));
        }
        app(Accruing::class)->decide($accrual, $second, true);
        $this->assertSame([[], false], [$this->undone(), $this->isPart()]);
    }

    /** 900 for goods with their installation, and nobody knows how much of it that is. The 300 of the master wait for whoever writes it. */
    public function test_an_invoice_with_installation(): void
    {
        $line = $this->line('2', '100');
        $deal = $this->deal('Elşən', 'volume', '5', $line, ['starts_on' => '2026-12-14']);
        $other = $this->deal('Rauf', 'fixed', '100', $line);
        $row = $this->invoice([[$line, '100', '9']], ['number' => 'A-7'])->lines()->sole();
        $this->divide($row, null);
        // For somebody who has earned nothing yet nobody has to know it. But whether it is the same work is asked at once.
        $asks = ['montage: Elşən, Dam örtüyü (B01-002) | İnvoys № A-7', 'montage: Rauf, Darvazanın quraşdırılması (B01-002) | İnvoys № A-7'];
        $this->assertSame([$asks, false], [$this->undone(), $this->isPart()]);
        $this->accepted($line, '60', [$deal->id => '60'], daysAgo: 1);
        $package = 'package: İnvoys № A-7, Dam örtüyü (B01-002) | haqqı gözləyir: Elşən';
        $this->assertSame([[$package, ...$asks], true], [$this->undone(), $this->isPart()]);
        $this->assertSame('Nə etmək lazımdır Paket bölünməyib: 1 İnvoysdakı qiymətin nə qədəri montajdır? Yazılana qədər ustanın haqqı sayılmır. İnvoys № A-7, Dam örtüyü (B01-002) haqqı gözləyir: Elşən', $this->toDo('finance'));
        $this->assertStringStartsWith('Nə etmək lazımdır Eyni işdir? Cavab yazılmayıb: 2 Bu işin montajı təchizatçının invoysunda da var. Ustanın gördüyü həmin işdirsə, iki dəfə sayılmamalıdır. Elşən, Dam örtüyü (B01-002) İnvoys № A-7', $this->toDo('manager'));
        $this->get(route('deals', $this->project->id))->assertSee('<a class="row" href="'.route('deals.show', $deal->id).'#montaj">', false);
        // Another work: then the price of the goods is none of his business. Of the other one it is the same work, and of what he has earned only the amount in the invoice is missing.
        $this->sameWork($deal, $row, 'other');
        $this->assertSame([[$asks[1]], false], [$this->undone(), $this->isPart()]);
        $this->accrue($other, who: 'director');
        $this->sameWork($other, $row, 'same');
        $this->assertSame([['package: İnvoys № A-7, Darvazanın quraşdırılması (B01-002) | haqqı gözləyir: Rauf'], true], [$this->undone(), $this->isPart()]);
        $this->divide($row, '300', '100');
        $this->assertSame([[], false], [$this->undone(), $this->isPart()]);
    }

    /** The report about 180 m² was approved before anybody had written the terms, and all of it was accrued by hand: 1 440. Then it is corrected to 150. */
    public function test_more_than_was_accepted(): void
    {
        $report = $this->accepted($this->plaster, '180', daysAgo: 1);
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-14']);
        $partner = $this->deal('Rauf', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-14', 'job' => (string) $deal->id]);
        $this->accrue($deal, '80');
        $this->accrue($partner, '100');
        $this->assertSame([], $this->undone());
        $this->correct($report, '150');
        // Nothing is taken back by itself, and nothing is missing either.
        $this->assertSame([['wage_over: 30 m², Suvaq (B01-001) | Elşən, Rauf'], false, '640.00', '800.00'], [$this->undone(), $this->isPart(), $this->owed($deal)[0], $this->owed($partner)[0]]);
        $this->assertSame('Nə etmək lazımdır Qəbul ediləndən çox hesablanıb: 1 Artıq hesablamanı ləğv edin və ya “Əvvəl hesablaşılıb” həcmini azaldın. 30 m², Suvaq (B01-001) Elşən, Rauf', $this->toDo('manager'));
        $this->get(route('deals', $this->project->id))->assertSee('<a class="row" href="'.route('deals.show', $partner->id).'#hesablamalar">', false);
        app(Accruing::class)->cancel($partner->accruals()->sole(), $this->people['manager'], 'Səhv ölçülüb');
        $this->assertSame(['left: 70 m², Suvaq (B01-001) | Elşən, Rauf'], $this->undone());
    }

    /** The project and the panel say why a sum is not whole. Every name leads to where it is put right, or at least to where this person may read about it. */
    public function test_every_reason_stands_beside_the_sum(): void
    {
        [$gate, $second] = [$this->arrived('Elşən'), $this->arrived('Tural')];
        $priceless = $this->deal('Rauf', 'day', who: 'manager');
        $said = 'Şərtlər yazılmayıb: Elşən; Tural Qiymət yazılmayıb: Rauf, Günlük';
        [$page, $panel] = [route('projects.show', $this->project->id), route('panel.show', [$this->project->id, 'maya'])];
        foreach ([$page, $panel] as $url) {
            $this->assertSame($said, $this->why($url));
            $this->get($url)->assertSee('<a href="'.route('deals.edit', $second->id).'">Tural</a>', false)->assertSee('<a href="'.route('deals.show', $priceless->id).'#qiymet">Rauf, Günlük</a>', false);
        }
        // What the goods have cost is not known either, and two answers are missing for that.
        $line = $this->line('2', '100');
        $this->bring($line, '10');
        $this->useOnSite($line, '4');
        $this->assertSame("Alış qiyməti məlum deyil: Dam örtüyü (B01-002). İnvoysu yazın, qiymət özü görünəcək. {$said}", $this->why($page));
        $this->get($page)->assertSee('<a href="'.route('stock.item', [$this->project->id, $line->ref()]).'">Dam örtüyü (B01-002)</a>', false)->assertSee('<a href="'.route('invoices.create').'">İnvoysu yazın</a>', false);
        // A manager who may see prices writes no invoices, and an estimator neither terms nor prices: he only reads about them.
        $this->people['pricing'] = $this->person('pricing', [Role::Manager], costs: true);
        $this->people['reader'] = $this->person('reader', [Role::Estimator], costs: true);
        $this->project->members()->attach([$this->people['pricing']->id, $this->people['reader']->id]);
        $this->assertSame("Alış qiyməti məlum deyil: Dam örtüyü (B01-002). İnvoys yazılanda qiymət özü görünəcək. {$said}", $this->why($page, 'pricing'));
        $this->get($page)->assertDontSee(route('invoices.create'));
        $this->assertSame([null, $said], [$this->toDo('reader'), $this->why(route('deals', $this->project->id), 'reader')]);
        $this->get(route('deals', $this->project->id))->assertSee('<a href="'.route('deals.show', $gate->id).'">Elşən</a>', false)->assertDontSee(route('deals.edit', $gate->id));
        // On their own page everybody finds above what he can do himself, and below only what others have to.
        $this->assertSame(['Şərtlər yazılmayıb: Elşən; Tural', null], [$this->why(route('deals', $this->project->id), 'finance'), $this->why(route('deals', $this->project->id), 'director')]);
        // Whoever does not see what masters cost is not told that something is missing there: he sees no sum it could be missing in.
        $this->people['buyer']->forceFill(['can_view_costs' => true])->save();
        foreach (['manager', 'foreman', 'buyer', 'storekeeper', 'finance'] as $who) {
            $this->switchTo($who)->get($page)->assertOk()->assertDontSee('Şərtlər yazılmayıb')->assertDontSee('Tural');
        }
    }

    /** A crew of two hundred would fill the page. What is not shown at once can be opened. */
    public function test_a_long_list_is_folded(): void
    {
        foreach (['Elşən', 'Rauf', 'Tural', 'Vaqif', 'Kamran', 'Orxan', 'Əli'] as $name) {
            $this->arrived($name);
        }
        $page = $this->switchTo('manager')->get(route('deals', $this->project->id))->assertOk()->getContent();
        [$shown, $folded] = explode('<details class="more">', explode('</section>', explode('id="ne-etmeli"', $page, 2)[1], 2)[0]);
        $this->assertStringContainsString('Şərtlər yazılmayıb: 7', $shown);
        $this->assertSame([3, 4], [substr_count($shown, '<a class="row"'), substr_count($folded, '<a class="row"')]);
        $this->assertStringContainsString('Daha 4', $folded);
        $this->assertStringEndsWith('Şərtlər yazılmayıb: Elşən; Rauf; Tural; Vaqif; Kamran və daha 2', $this->why(route('projects.show', $this->project->id)));
    }

    /** 40 m² on a day before the terms, 60 while they are in force and 50 of another work: 40 and 50 have no terms. Our own people may have done them, so nothing is missing in the cost. */
    public function test_accepted_work_that_nobody_has_terms_for(): void
    {
        [$paint, $page] = [$this->line('2', '100', more: ['name' => 'Boya', 'kind' => 'work', 'purchase_price' => null]), route('deals', $this->project->id)];
        $list = function (string $who) use ($page): ?string {
            $parts = explode('<details class="more" id="sertsiz"', $this->switchTo($who)->get($page)->assertOk()->getContent(), 2);

            return isset($parts[1]) ? $this->said('<details'.explode('</details>', $parts[1], 2)[0]) : null;
        };
        $this->accepted($paint, '30', daysAgo: 11);
        $this->accepted($this->plaster, '40', daysAgo: 5);
        // As long as nobody has terms in this project, nobody is paid through this page.
        $this->assertNull($list('manager'));
        $this->deal('Vaqif', 'fixed', '900', more: ['starts_on' => '2026-12-15']);
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-18', 'ends_on' => '2026-12-19']);
        $this->accepted($this->plaster, '60', [$deal->id => '60'], daysAgo: 2);
        $first = $this->accepted($paint, '80', daysAgo: 3);
        $this->correct($first, '50');
        $this->accepted($paint, '7.5', daysAgo: 1);
        $about = 'Bu işlər qəbul edilib, amma o günlərdə heç bir usta ilə razılaşma olmayıb. Öz işçiləriniz görübsə, heç nə etmək lazım deyil.';
        $rows = ['Boya B01-002 57,5 m² 18.12.2026 – 20.12.2026', 'Suvaq B01-001 40 m² 16.12.2026'];
        $this->assertSame("Şərt yazılmayan işlər: 2 {$about} Usta görübsə, razılaşma yazın. İş Qəbul edilib Hansı günlər {$rows[0]} Razılaşma yaz {$rows[1]} Razılaşma yaz", $list('manager'));
        $this->get($page)->assertSee(e(route('deals.create', [$this->project->id, 'nov' => 'hecm', 'movqe' => $paint->id])), false)->assertDontSee('id="sertsiz" open', false);
        $this->get("{$page}?sertsiz=1")->assertSee('id="sertsiz" open', false);
        // Whoever writes no terms reads the same.
        $this->assertSame("Şərt yazılmayan işlər: 2 {$about} İş Qəbul edilib Hansı günlər {$rows[0]} {$rows[1]}", $list('foreman'));
        $this->assertSame([[], false], [$this->undone(), $this->isPart()]);
        $this->deal('Rauf', 'volume', '3', $paint, ['starts_on' => '2026-12-01']);
        $this->assertStringStartsWith('Şərt yazılmayan işlər: 1 ', $list('manager'));
        // Those terms begin earlier, so they are the first ones now, and all of the paint has terms.
        $this->assertSame(['left: 87,5 m², Boya (B01-002) | Rauf'], $this->undone());
    }

    /** In a closed project money can still be paid, but nothing can be written down any more. So the question before names all of it, whoever has to do it. */
    public function test_the_question_before_a_project_is_closed(): void
    {
        $page = route('projects.show', [$this->project->id, 'bagla' => 1]);
        $points = function (string $who) use ($page): array {
            preg_match('/<details class="danger" id="bagla".*?<ul>(.*?)<\/ul>/s', $this->switchTo($who)->get($page)->assertOk()->getContent(), $found);

            return array_map($this->said(...), array_filter(explode('</li>', $found[1] ?? ''), fn (string $point) => trim($point) !== ''));
        };
        $this->assertSame([], $points('manager'));
        $this->arrived('Tural');
        $deal = $this->deal('Rauf', 'fixed', '900', more: ['title' => 'Darvaza']);
        $this->accrue($deal);
        $this->accrue($this->deal('Elşən', 'fixed', '100', more: ['title' => 'Hasar']), who: 'director');
        [$vaqif, $kamran] = [$this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']), $this->deal('Kamran', 'day', '35')];
        $this->deal('Orxan', 'month', '1200', more: ['starts_on' => '2026-12-25']);
        // Nobody decides about what he has written himself.
        $undone = ['Şərtlər yazılmayıb: Tural', 'Hesablama təsdiq gözləyir: Rauf, Darvaza. Özünüz yazdığınızı başqa layihə rəhbəri və ya şirkət rəhbəri təsdiqləyir.'];
        $toDirector = ['Şərtlər yazılmayıb: Tural', 'Hesablama təsdiq gözləyir: Rauf, Darvaza'];
        $rest = 'Borc ödənilənə qədər layihəni “Təhvil verilib” statusunda saxlamaq daha yaxşıdır.';
        $month = fn (string $names) => "Bu ayın maaşı hələ təsdiqlənməyib: {$names}. Əvvəlcə “İşdən çıxıb” yazın və günlərini təsdiqləyin.";
        $this->assertSame([...$undone, $month('Vaqif'), "Ödənilməmiş borc var (ustalar və texnika üzrə). {$rest}"], $points('manager'));
        $this->assertSame([...$toDirector, $month('Vaqif'), "Ödənilməmiş borc: 100,00 AZN (ustalar və texnika üzrə). {$rest}"], $points('director'));
        $this->get($page)->assertSee('<a href="'.route('deals', $this->project->id).'#ne-etmeli">Şərtlər yazılmayıb: Tural</a>', false);
        // A day wage waits as soon as he has been there.
        $this->mark($kamran, '2026-12-21');
        $this->spend('50');
        $this->assertSame([...$toDirector, $month('Vaqif; Kamran'), "Ödənilməmiş borc: 150,00 AZN (ustalar və texnika üzrə 100,00; əlavə xərclər üzrə 50,00). {$rest}"], $points('director'));
        // He leaves today and is paid today.
        $this->leave($vaqif)->assertSessionHasNoErrors();
        $this->assertSame(['Bu ayın maaşı hələ təsdiqlənməyib: Vaqif. Günlərini təsdiqləyin.', $month('Kamran')], array_slice($points('manager'), 2, 2));
        $this->leave($kamran)->assertSessionHasNoErrors();
        $this->assertContains('Bu ayın maaşı hələ təsdiqlənməyib: Vaqif; Kamran. Günlərini təsdiqləyin.', $points('manager'));
        $this->get($page)->assertSee('<a href="'.route('salaries', [$this->project->id, 'ay' => '2026-12']).'">Bu ayın maaşı', false);
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame([...$undone, "Ödənilməmiş borc var (ustalar və texnika üzrə, əlavə xərclər üzrə). {$rest}"], $points('manager'));
        // Whoever has left before has a month that is over.
        $this->leave($this->deal('Əli', 'month', '1000', more: ['starts_on' => '2026-12-01']), '2026-12-18')->assertSessionHasNoErrors();
        $this->assertSame([...$undone, 'Ay təsdiqlənməyib: Dekabr 2026'], array_slice($points('manager'), 0, 3));
    }

    /** The manager closes the project, and finance knows the prices. He is told whose it is, and led to where he can read about it: the block "Nə etmək lazımdır" has only what is his. */
    public function test_the_question_before_closing_leads_to_what_it_names(): void
    {
        $asked = function (string $who): array {
            preg_match('/<details class="danger" id="bagla".*?<ul>(.*?)<\/ul>/s', $this->switchTo($who)->get(route('projects.show', [$this->project->id, 'bagla' => 1]))->assertOk()->getContent(), $list);
            preg_match_all('/<a href="([^"]+)">(.*?)<\/a>/s', $list[1], $found);

            return array_combine($found[2], $found[1]);
        };
        [$vuqar, $rauf] = [$this->deal('Vüqar', 'day'), $this->deal('Rauf', 'fixed', '900', more: ['title' => 'Darvaza'])];
        $mine = $this->accrue($rauf);
        $line = $this->line('2', '100');
        $elshan = $this->deal('Elşən', 'volume', '5', $line, ['starts_on' => '2026-12-14']);
        $row = $this->invoice([[$line, '100', '9']])->lines()->sole();
        $this->divide($row, null)->assertSessionHasNoErrors();
        $this->accepted($line, '60', [$elshan->id => '60'], daysAgo: 1);
        $block = route('deals', $this->project->id).'#ne-etmeli';
        $asks = $asked('manager');
        $this->assertSame([
            'Qiymət yazılmayıb: Vüqar, Günlük. Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazır.' => route('deals.show', $vuqar->id).'#qiymet',
            'Hesablama təsdiq gözləyir: Rauf, Darvaza. Özünüz yazdığınızı başqa layihə rəhbəri və ya şirkət rəhbəri təsdiqləyir.' => route('accruals.show', $mine->id),
            'Paket bölünməyib: İnvoys № '.$row->invoice->number.', Dam örtüyü (B01-002). Montajın məbləğini maliyyə əməkdaşı və ya şirkət rəhbəri yazır.' => route('deals.show', $elshan->id).'#montaj',
            'Eyni işdir? Cavab yazılmayıb: Elşən, Dam örtüyü (B01-002)' => $block,
        ], array_slice($asks, 0, 4));
        foreach (array_slice(array_values($asks), 0, 3) as $at => $url) {
            $this->assertStringContainsString([$missing = 'Qiymət hələ yazılmayıb. Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazır.', 'Şirkət rəhbərinin qərarı gözlənilir', 'Montajın məbləği invoysda ayrılmayıb'][$at], $this->said($this->get($url)->assertOk()));
        }
        // Whoever writes the price reads of it above the box for it, and once it is there nothing is missing.
        $this->assertStringNotContainsString($missing, $this->said($this->switchTo('finance')->get(route('deals.show', $vuqar->id))->assertOk()));
        $this->price($vuqar, '45')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('yazılmayıb. Qiyməti', $this->said($this->switchTo('manager')->get(route('deals.show', $vuqar->id))->assertOk()));
        $this->assertStringNotContainsString('45,00', $this->said($this->get(route('deals.show', $vuqar->id))));
        // The director can do all of it. Whoever has something of his own there finds it in the block.
        $this->assertSame([$block], array_values(array_unique(array_slice(array_values($asked('director')), 0, 4))));
        $this->assertStringNotContainsString('yazır', implode(' ', array_keys($asked('director'))));
    }

    /** Whoever sees the cash but not what people earn is told that there is a debt, and to whom. The total would say the rest. */
    public function test_the_question_before_closing_says_no_sum_that_is_closed(): void
    {
        $this->accrue($this->deal('Elşən', 'fixed', '1234.56'), who: 'director');
        $this->spend('50');
        $this->people['both'] = $this->person('both', [Role::Manager, Role::Buyer]);
        $this->project->members()->attach($this->people['both']);
        $page = $this->said($this->switchTo('both')->get(route('projects.show', [$this->project->id, 'bagla' => 1]))->assertOk());
        $this->assertStringContainsString('Ödənilməmiş borc var (ustalar və texnika üzrə, əlavə xərclər üzrə).', $page);
        $this->assertStringNotContainsString('234,56', $page);
        $this->assertStringNotContainsString('284,56', $page);
    }

    /** In a closed project nobody can do anything about it: the page says why the sum is not whole, and asks nobody. */
    public function test_a_closed_project_asks_nobody(): void
    {
        $deal = $this->arrived('Elşən');
        $this->accepted($this->plaster, '40', daysAgo: 0);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([null, 'Şərtlər yazılmayıb: Elşən', 'Şərtlər yazılmayıb: Elşən'], [$this->toDo('director'), $this->why(route('deals', $this->project->id)), $this->why(route('projects.show', $this->project->id))]);
        $this->get(route('projects.show', $this->project->id))->assertSee('<a href="'.route('deals.show', $deal->id).'">Elşən</a>', false);
        $this->get(route('deals', $this->project->id))->assertSee('Şərt yazılmayan işlər: 1')->assertDontSee(route('deals.edit', $deal->id))->assertDontSee('Razılaşma yaz');
    }

    /** The page asks the database as often for fifty people as for two. */
    public function test_the_block_asks_the_database_as_often_for_many_as_for_few(): void
    {
        $line = $this->line('2', '100');
        $add = function (array $names) use ($line): void {
            foreach ($names as $name) {
                $this->arrived($name);
                $this->deal("{$name} 2", 'day', who: 'manager');
                $this->accrue($this->deal("{$name} 3", 'fixed', '900'));
                $this->deal("{$name} 4", 'month', '1500', more: ['starts_on' => '2026-10-01']);
                $deal = $this->deal("{$name} 5", 'volume', '5', $line, ['starts_on' => '2026-12-01', 'job' => Deals::OTHER]);
                $this->accrue($deal, '1');
            }
        };
        $this->divide($this->invoice([[$line, '100', '9']])->lines()->sole(), null);
        $this->accepted($line, '10');
        $count = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $found = Undone::of($this->project->fresh())->countBy('kind')->all();
            $log = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame(['terms', 'wage_price', 'accrual', 'salary', 'left', 'package', 'montage'], array_keys($found));

            return $log;
        };
        $add(['Elşən', 'Rauf']);
        $few = $count();
        $add(['Tural', 'Vaqif', 'Kamran', 'Orxan']);
        $this->assertSame($few, $count());
        $this->assertLessThan(24, $few);
    }

    /** Whatever leaves something out of the cost has a reason with its page, and what has a reason leaves something out. */
    public function test_nothing_is_missing_without_a_reason(): void
    {
        $says = function (): void {
            $reasons = Undone::of($this->project->fresh())->filter(fn (Undone $one) => $one->isPart())->count();
            $this->assertSame($this->isPart(), $reasons > 0);
            $this->assertSame($reasons, (new ProjectMoney($this->project->fresh()))->undone()->count());
        };
        $says();
        $deal = $this->deal('Elşən', 'volume', line: $this->plaster, more: ['starts_on' => '2026-12-01'], who: 'manager');
        $says();
        $this->accepted($this->plaster, '100', daysAgo: 1);
        $says();
        $this->price($deal, '8')->assertSessionHasNoErrors();
        $says();
        $this->accrue($deal, '100');
        $says();
        Labour::change($this->project, fn () => $this->arrived('Rauf'));
        $says();
        $this->travelTo('2027-02-01 10:00');
        $says();
    }

    /** Zaur shares the work, but begins only in January, and nothing can be written for him before that. */
    public function test_unpaid_work_leads_to_somebody_who_has_begun(): void
    {
        $this->accepted($this->plaster, '60', daysAgo: 5);
        $zaur = $this->deal('Zaur', 'volume', '8', $this->plaster, ['starts_on' => '2027-01-10']);
        $share = ['job' => (string) $zaur->refresh()->job_id];
        $former = $this->deal('Tural', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01', 'ends_on' => '2026-12-17', ...$share]);
        $url = fn () => Undone::of($this->project->fresh())->firstWhere('kind', 'left')->url($this->people['manager']);
        $this->assertSame(route('deals.show', $former->id), $url());
        $this->switchTo('manager')->get($url())->assertSee('>Hesabla</a>', false);
        $now = $this->deal('Fərid', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-10', ...$share]);
        $this->assertSame(route('deals.show', $now->id), $url());
    }

    /** Only the price is missing: the manager can do nothing about the month, and finance is asked for the price. */
    public function test_a_month_without_a_price_is_not_asked_for(): void
    {
        $deal = $this->deal('Vüqar', 'month', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-01', '2026-12-31');
        $this->travelTo('2027-01-04 10:00');
        $this->assertSame(['wage_price: Vüqar, Aylıq maaş | 01.12.2026 tarixindən'], $this->undone());
        $waits = fn () => str_contains(Waiting::of($this->people['manager'])->toJson(JSON_UNESCAPED_UNICODE), 'Dekabr 2026, 1 nəfər');
        $this->assertSame([null, false], [$this->toDo('manager'), $waits()]);
        $this->price($deal, '1500', '2026-12-01')->assertSessionHasNoErrors();
        $this->assertSame([['salary: Dekabr 2026 | 1 nəfər: Vüqar'], true], [$this->undone(), $waits()]);
    }
}
