<?php

namespace Tests\Feature;

use App\Http\Controllers\DealController;
use App\Models\Accrual;
use App\Models\Attendance;
use App\Models\DailyReport;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\LogEntry;
use App\Models\Performer;
use App\Support\Estimate\Estimates;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\PressesButtons;
use Tests\TestCase;

/** On what terms masters, crews and contractors work in a project: how they are paid, how much, and from which day on. */
class DealsTest extends TestCase
{
    use BuildsProject, PressesButtons, RefreshDatabase;

    private EstimateLine $plaster;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-20 10:00');
        $this->buildProject();
        $this->plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
    }

    private function post_(Performer|string $whom, string $kind, ?string $price = null, ?EstimateLine $line = null, array $more = [], string $who = 'director'): TestResponse
    {
        return $this->switchTo($who)->post(route('deals.create', $this->project->id), $this->dealForm($whom, $kind, $price, $line, $more));
    }

    /** The form of the terms as it stands, some of it typed anew. */
    private function change(Deal $deal, array $typed, string $who = 'director'): TestResponse
    {
        $deal->refresh();
        $stands = [
            'nov' => array_search($deal->kind ?? 'day', DealController::KINDS, true), 'movqe' => $deal->estimate_line_id ?? 'yox', 'performer_id' => $deal->performer_id, 'starts_on' => $deal->starts_on->format('Y-m-d'), 'ends_on' => $deal->ends_on?->format('Y-m-d'),
            'responsible_id' => $deal->responsible_id ?? $this->people['foreman']->id, 'site_id' => $deal->site_id, 'title' => $deal->title, 'month_rule' => $deal->month_rule ?? 'workdays', 'unit' => $deal->unit, 'quantity' => $deal->quantity, 'settled_quantity' => $deal->settled_quantity, ...$typed,
        ];
        $page = route('deals.edit', [$deal->id, 'nov' => $stands['nov'], 'movqe' => $stands['movqe']]);

        // A browser sends nothing but texts.
        return $this->switchTo($who)->from($page)->put($page, [...array_map(fn (mixed $value) => is_int($value) ? (string) $value : $value, $stands), 'version' => $this->versionOf($page)]);
    }

    /** @return list<string> the prices that count, with their first days */
    private function prices(Deal $deal): array
    {
        return $deal->rates()->get()->map(fn ($rate) => $rate->starts_on->format('d.m').' '.str_replace("\u{00A0}", ' ', price($rate->price)))->all();
    }

    public function test_four_ways_of_paying(): void
    {
        // Whoever cannot write the terms is told who does.
        foreach (['finance', 'estimator'] as $role) {
            $this->switchTo($role)->get(route('deals', $this->project->id))->assertOk()->assertSee('Hələ heç kimlə razılaşma yoxdur')->assertSee('Razılaşmanı layihə rəhbəri yazır.');
        }
        $this->switchTo('director')->get(route('deals', $this->project->id))->assertOk()->assertSee('Hələ heç kimlə razılaşma yoxdur')->assertSee('Yuxarıdakı düymə ilə başlayın.');
        $page = $this->get(route('deals.create', $this->project->id))->assertOk()->assertSee('Haqqı necə hesablanır?');
        foreach (DealController::KINDS as $kind) {
            $page->assertSee(Deal::KINDS[$kind]);
        }
        // A machine is written at the gate, where nobody has to know yet how it is paid.
        $page->assertDontSee([Deal::KINDS['hour'], Deal::KINDS['trip']])->assertSee(route('deals.machine', $this->project->id), false);
        $salary = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01', 'title' => 'Çilingər']);
        $this->assertSame(['month', 'workdays', null, null, null, null], array_values($salary->only(['kind', 'month_rule', 'estimate_line_id', 'unit', 'quantity', 'job_id'])));
        $crew = $this->deal('Rəşadın dəstəsi', 'day', '30', more: ['performer_kind' => 'crew', 'site_id' => $this->plaster->site_id]);
        $this->assertSame(['day', null, $this->plaster->site_id], array_values($crew->only(['kind', 'month_rule', 'site_id'])));
        // A crew by the day is paid for everybody in it.
        $this->assertStringContainsString('Bir nəfər üçün gündə: 30,00 AZN', $this->said($this->get(route('deals.show', $crew->id))->assertOk()));
        // It is in the list by now, but not for a salary.
        $this->get(route('deals.create', [$this->project->id, 'nov' => 'gunluk']))->assertSee('Rəşadın dəstəsi, briqada');
        $this->get(route('deals.create', [$this->project->id, 'nov' => 'ayliq']))->assertSee('Vaqif, usta')->assertDontSee('Rəşadın dəstəsi');
        $plasterer = $this->deal('Elşən', 'volume', '8,1234', $this->plaster, ['quantity' => '500']);
        $this->assertSame(['volume', $this->plaster->id, 'm²', '500.0000', $plasterer->id, $this->plaster->site_id], array_values($plasterer->only(['kind', 'estimate_line_id', 'unit', 'quantity', 'job_id', 'site_id'])));
        $gate = $this->deal('Beton Servis', 'fixed', '900', more: ['performer_kind' => 'company', 'title' => 'Darvaza', 'lines' => [['name' => 'Dirəklər', 'amount' => '400'], ['name' => '', 'amount' => ''], ['name' => ' Qapı ', 'amount' => '500']]]);
        $this->assertSame([['Dirəklər', '400.00', 1], ['Qapı', '500.00', 2]], $gate->stages->map(fn ($stage) => [$stage->name, $stage->amount, $stage->position])->all());
        $this->assertSame([['01.12 1 500,00'], ['20.12 30,00'], ['20.12 8,1234'], ['20.12 900,00']], array_map($this->prices(...), [$salary, $crew, $plasterer, $gate]));
        $list = $this->said($this->get(route('deals', $this->project->id))->assertOk());
        foreach (['Çilingər Aylıq maaş, 01.12.2026 tarixindən', 'Günlük 20.12.2026 tarixindən', 'Suvaq (B01-001) Həcm üzrə, 20.12.2026 tarixindən, razılaşılan həcm 500 m²', 'Darvaza Bütün iş üçün (götürə), 20.12.2026 tarixindən 900,00'] as $said) {
            $this->assertStringContainsString($said, $list);
        }
        foreach ([$salary, $crew, $plasterer, $gate] as $deal) {
            $this->get(route('deals.show', $deal->id))->assertOk()->assertSee($deal->performer->name);
            $this->get(route('deals.edit', $deal->id))->assertOk();
        }
        // Never a sum in the journal.
        $this->assertSame(['Razılaşma yazıldı: Vaqif, Çilingər', 'Razılaşma yazıldı: Beton Servis, Darvaza'], [LogEntry::where('text', 'like', 'Razılaşma%')->value('text'), LogEntry::latest('id')->value('text')]);
    }

    /** What the form needs stands in it already, and only what this way of paying needs. */
    public function test_the_form_knows_most_of_it(): void
    {
        $create = fn (string $kind, string $more = '') => route('deals.create', $this->project->id)."?nov={$kind}{$more}";
        $page = $this->switchTo('director')->get($create('hecm', "&movqe={$this->plaster->id}"))->assertOk()->assertSee($this->plaster->code())->assertSee('Smetada bu işin qiyməti: 5,00 AZN, 1 m² üçün.');
        foreach (['name="starts_on" type="date"  value="2026-12-20"', 'name="unit" type="text"  value="m²"', 'name="quantity" type="text"  value="500"'] as $box) {
            $page->assertSee($box, false);
        }
        $this->assertMatchesRegularExpression('/<option value="'.$this->people['foreman']->id.'" selected>/', $page->getContent());
        foreach (['name="month_rule"', 'name="site_id"', 'name="lines['] as $box) {
            $page->assertDontSee($box, false);
        }
        $page = $this->get($create('ayliq'))->assertOk()->assertSee('value="workdays" checked', false)->assertSee('name="site_id"', false);
        foreach (['name="unit"', 'name="quantity"', 'name="performer_kind"', 'name="lines['] as $box) {
            $page->assertDontSee($box, false);
        }
        $this->get($create('goture'))->assertOk()->assertSee('Smetada yoxdur.')->assertSee('name="lines[3][amount]"', false);
        // Volume belongs to a line of the estimate, so that one comes first.
        foreach (['', '&movqe=yox'] as $none) {
            $this->get($create('hecm', $none))->assertRedirect(route('deals.line', [$this->project->id, 'nov' => 'hecm']))->assertSessionMissing('warning');
        }
        $this->get(route('deals.line', [$this->project->id, 'nov' => 'hecm', 'q' => 'suvaq']))->assertOk()->assertSee(e($create('hecm', "&movqe={$this->plaster->id}")), false)->assertSee('name="nov" value="hecm"', false);
        $this->get($create('hecm', '&movqe=999'))->assertRedirect()->assertSessionHas('warning', 'Bu mövqe smetada yoxdur və ya çıxarılıb. Başqa mövqe seçin.');
        // Whoever sees costs, but writes no wages, and the other way round.
        $this->switchTo('manager')->get($create('hecm', "&movqe={$this->plaster->id}"))->assertOk()->assertDontSee('5,00')->assertDontSee('name="price"', false)->assertSee('Qiyməti maliyyə əməkdaşı və ya şirkət rəhbəri yazacaq.');
        $this->get($create('hecm', "&movqe[]={$this->plaster->id}"))->assertStatus(400);
    }

    public function test_what_is_missing_is_said_beside_the_box(): void
    {
        $this->post_('Elşən', 'fixed', '900', more: ['title' => ''])->assertSessionHasErrors(['title' => 'Nə iş görəcək? Yazın.']);
        $this->post_('Elşən', 'day', '35', more: ['starts_on' => ''])->assertSessionHasErrors(['starts_on' => 'İlk iş gününü yazın.']);
        $this->post_('Elşən', 'day', '35', more: ['responsible_id' => $this->people['buyer']->id])->assertSessionHasErrors(['responsible_id' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.']);
        $this->post_('Elşən', 'day', '-5')->assertSessionHasErrors('price');
        $this->post_('Elşən', 'day', '35,555')->assertSessionHasErrors('price');
        $this->post_('Elşən', 'volume', '8', $this->plaster, ['unit' => ''])->assertSessionHasErrors(['unit' => 'Ölçü vahidini yazın. Məsələn: m²']);
        $this->post_('Elşən', 'volume', '8', $this->plaster, ['quantity' => '0'])->assertSessionHasErrors('quantity');
        $this->post_('Elşən', 'volume', '8', $this->plaster, ['quantity' => '100', 'settled_quantity' => '101'])->assertSessionHasErrors(['settled_quantity' => 'Əvvəl hesablaşılan həcm razılaşılan həcmdən çoxdur: 100 m².']);
        $crew = $this->performer('Rəşadın dəstəsi', 'crew');
        $this->post_($crew, 'month', '1500')->assertSessionHasErrors(['performer_id' => 'Aylıq maaş yalnız usta üçündür: Rəşadın dəstəsi siyahıda “Briqada” kimi yazılıb.']);
        $foreign = $this->makeProject('Körpü')->sites()->firstOrCreate(['code' => 'B09'], ['name' => 'Başqa']);
        $this->post_('Elşən', 'day', '35', more: ['site_id' => $foreign->id])->assertSessionHasErrors(['site_id' => 'Binanı siyahıdan seçin.']);
        $this->post_('Elşən', 'volume', '8', $this->line('1', '100', project: $this->project->newQuery()->firstWhere('name', 'Körpü')))->assertRedirect(route('deals.line', [$this->project->id, 'nov' => 'hecm']));
        $this->assertSame([0, 1], [Deal::count(), Performer::count()]);
    }

    /** 500 m² at 8 are 4 000. A new price changes only what is still ahead: 1 440 + 320 × 9 = 4 320. */
    public function test_what_was_agreed_follows_the_price_of_today(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '500']);
        $agreed = fn () => (string) Deals::agreed($this->wages()->deals[$deal->id]);
        $this->assertSame('4000.00', $agreed());
        $this->accepted($this->plaster, '180', [$deal->id => '180']);
        $this->assertSame(['4000.00', ['1440.00', '0.00', '1440.00', '0.00']], [$agreed(), $this->owed($deal)]);
        $this->travelTo('2026-12-21 10:00');
        $this->price($deal, '9', '2026-12-21')->assertSessionHasNoErrors()->assertSessionHas('success', 'Qiymət yazıldı.');
        $this->assertSame(['4320.00', ['1440.00', '0.00', '1440.00', '0.00'], ['20.12 8,00', '21.12 9,00']], [$agreed(), $this->owed($deal), $this->prices($deal)]);
        $page = $this->said($this->get(route('deals.show', $deal->id))->assertOk());
        foreach (['Razılaşılan həcm 500 m²', 'Hesablanan həcm 180 m²', 'İşin qalan hissəsi 320 m²', 'Razılaşılıb 4 320,00 AZN', 'Hesabatlarda qəbul edilib: 180 m², hesablanıb: Elşən 180 m². Qalır: 0 m².'] as $said) {
            $this->assertStringContainsString($said, $page);
        }
    }

    /** More than was agreed is no mistake, but it is said. */
    public function test_more_than_was_agreed(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '100']);
        $this->accepted($this->plaster, '120', [$deal->id => '120']);
        $this->switchTo('foreman')->get(route('deals.show', $deal->id))->assertOk()->assertSee('razılaşmadan çox: 20 m²', false);
        $this->assertSame('960.00', (string) Deals::agreed($this->wages()->deals[$deal->id]));
    }

    /** One set of the estimate, a hundred and twenty points in the terms: nobody can compare them, so the terms are the limit. */
    public function test_another_unit_than_the_estimate(): void
    {
        $wiring = $this->line('2', '1', more: ['name' => 'Elektrik işləri', 'unit' => 'dəst', 'kind' => 'work']);
        $this->post_('Elşən', 'volume', '5', $wiring, ['unit' => 'nöqtə'])->assertSessionHasErrors(['quantity' => 'Ölçü vahidi smetadakından fərqlidir. Həcmi yazın: bundan çox hesablanmayacaq.']);
        $deal = $this->deal('Elşən', 'volume', '5', $wiring, ['unit' => 'nöqtə', 'quantity' => '120']);
        $this->assertSame([null, false, '600.00'], [$deal->job_id, $deal->isCompared(), (string) Deals::agreed($this->wages()->deals[$deal->id])]);
        $this->get(route('deals.show', $deal->id))->assertSee('Ölçü vahidi fərqlidir, hesabatla tutuşdurulmur.')->assertSee('Qalır: 120 nöqtə.');
        // Fifty wait for the director: the whole of it is still the same.
        $this->accrue($deal, '50');
        $this->assertSame(['600.00', '250.00'], [(string) Deals::agreed($row = $this->wages()->deals[$deal->id]), (string) $row->waiting]);
        // The same unit written another way is the same unit.
        $this->assertTrue($this->deal('Rauf', 'volume', '5', $wiring, ['unit' => ' DƏST '])->isCompared());
    }

    public function test_two_on_one_line_share_the_job_or_do_different_ones(): void
    {
        $first = $this->deal('Elşən', 'volume', '3', $this->plaster);
        $form = route('deals.create', [$this->project->id, 'nov' => 'hecm', 'movqe' => $this->plaster->id]);
        // The plan does not stand in the box a second time.
        $page = $this->get($form)->assertSee('Bu iş üzrə artıq razılaşma var. Bu həmin işdir?')->assertSee('Eyni işi bölüşürlər: Elşən')->assertSee('Başqa işdir');
        $this->assertMatchesRegularExpression('/<input[^>]*name="quantity"[^>]*value=""/', $page->getContent());
        $this->post_('Rauf', 'volume', '3', $this->plaster)->assertSessionHasErrors(['job' => 'Bu mövqe üzrə artıq razılaşma var. Seçin: eyni işi bölüşürlər, yoxsa bu başqa işdir?']);
        $second = $this->deal('Rauf', 'volume', '3', $this->plaster, ['job' => (string) $first->id]);
        $other = $this->deal('Tural', 'volume', '5', $this->plaster, ['job' => Deals::OTHER]);
        $this->assertSame([$first->id, $first->id, $other->id], [$first->refresh()->job_id, $second->job_id, $other->job_id]);
        $this->get(route('deals.show', $second->id))->assertSee('Eyni işi bölüşür')->assertSee(route('deals.show', $first->id));
        $this->post_('Elşən', 'volume', '4', $this->plaster, ['job' => (string) $first->id])->assertSessionHasErrors(['performer_id' => 'Elşən: bu iş üzrə onunla artıq razılaşma var, 20.12.2026 tarixindən. Günlər üst-üstə düşməməlidir.']);
        $this->post_('Vaqif', 'volume', '4', $this->plaster, ['job' => '999'])->assertSessionHasErrors('job');
        // The job has the number of its first terms. They go, and the others keep it under the number of the next ones.
        $third = $this->deal('Vaqif', 'volume', '3', $this->plaster, ['job' => (string) $first->id]);
        $this->delete(route('deals.drop', [$this->project->id, $first->id]), ['version' => Deals::version($first->refresh())])->assertSessionHasNoErrors();
        $this->assertSame([$second->id, $second->id, $other->id], [$second->refresh()->job_id, $third->refresh()->job_id, $other->refresh()->job_id]);
        // The second one turns out to do something else.
        $this->change($second, ['job' => Deals::OTHER])->assertSessionHasNoErrors();
        $this->assertSame([$second->id, $third->id], [$second->refresh()->job_id, $third->refresh()->job_id]);
        $this->change($second, ['job' => (string) $third->id])->assertSessionHasNoErrors();
        $this->assertSame([$third->id, $third->id], [$second->refresh()->job_id, $third->refresh()->job_id]);
        // Moved to another line: the job stays with the one who is left.
        $paint = $this->line('2', '100', more: ['name' => 'Boya']);
        $this->change($third, ['movqe' => (string) $paint->id])->assertSessionHasNoErrors();
        $this->assertSame([$second->id, $third->id, $paint->id], [$second->refresh()->job_id, $third->refresh()->job_id, $third->estimate_line_id]);
    }

    public function test_the_stages_are_the_whole_sum(): void
    {
        $stages = fn (string ...$amounts) => ['lines' => array_map(fn (string $amount, int $at) => ['name' => 'Mərhələ '.($at + 1), 'amount' => $amount], $amounts, array_keys($amounts))];
        $this->post_('Elşən', 'fixed', '900', more: $stages('400', '450'))->assertSessionHasErrors(['stages' => 'Mərhələlərin cəmi 850,00 AZN, bütün iş isə 900,00 AZN-dir. 50,00 AZN çatmır.']);
        $this->post_('Elşən', 'fixed', '900', more: $stages('400', '600'))->assertSessionHasErrors(['stages' => 'Mərhələlərin cəmi '.azn('1000').' AZN, bütün iş isə 900,00 AZN-dir. 100,00 AZN artıqdır.']);
        $this->post_('Elşən', 'fixed', '900', more: $stages('400', ''))->assertSessionHasErrors(['lines.1.amount' => 'Bu mərhələnin məbləğini yazın.']);
        $this->post_('Elşən', 'fixed', null, more: $stages('400', '500'))->assertSessionHasErrors(['price' => 'Bütün işin məbləğini də yazın. Mərhələlərin cəmi: 900,00 AZN.']);
        $this->post_('Elşən', 'fixed', '900', more: ['lines' => [['name' => '', 'amount' => '900']]])->assertSessionHasErrors(['lines.0.name' => 'Mərhələnin adını yazın.']);
        $this->post_('Elşən', 'fixed', '900', more: $stages(...array_fill(0, 21, '1')))->assertSessionHasErrors('lines');
        $this->assertSame(0, Deal::count());
        // The manager writes what the stages are, somebody else what they cost.
        $deal = $this->deal('Elşən', 'fixed', '900', more: $stages('400', '500'), who: 'manager');
        $this->assertSame([[], [null, null]], [$this->prices($deal), $deal->stages->pluck('amount')->all()]);
        $ids = $deal->stages->modelKeys();
        $amounts = fn (string ...$sums) => ['lines' => array_map(fn (string $sum) => ['amount' => $sum], array_combine($ids, $sums))];
        $this->price($deal, '900', more: $amounts('400', '400'), who: 'finance')->assertSessionHasErrors(['stages' => 'Mərhələlərin cəmi 800,00 AZN, bütün iş isə 900,00 AZN-dir. 100,00 AZN çatmır.']);
        $this->price($deal, '900', more: $amounts('400', ''), who: 'finance')->assertSessionHasErrors("lines.{$ids[1]}.amount");
        $this->price($deal, '900', more: $amounts('400', '500'), who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame([['20.12 900,00'], ['400.00', '500.00']], [$this->prices($deal), $deal->stages()->pluck('amount')->all()]);
        $this->switchTo('manager')->get(route('deals.show', $deal->id))->assertOk()->assertSee('Mərhələ 1')->assertDontSee('400,00')->assertDontSee('900,00');
        // Whoever does not see the sums leaves them alone as long as the stages stay what they are.
        $this->change($deal, $stages('', ''), 'manager')->assertSessionHasNoErrors();
        $this->assertSame(['400.00', '500.00'], $deal->stages()->pluck('amount')->all());
        $this->change($deal, ['lines' => [['name' => 'Yalnız biri']]], 'manager')->assertSessionHasNoErrors();
        $this->assertSame([['Yalnız biri', null]], $deal->stages()->get()->map(fn ($stage) => [$stage->name, $stage->amount])->all());
    }

    public function test_a_price_begins_on_a_day(): void
    {
        $deal = $this->deal('Elşən', 'volume', null, $this->plaster, ['starts_on' => '2026-12-05']);
        $this->get(route('deals.show', $deal->id))->assertSee('Qiymət hələ yazılmayıb.');
        // The first price is that of the first day, whatever day was typed.
        $this->price($deal, '8', '2026-12-18', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame(['05.12 8,00'], $this->prices($deal));
        $this->price($deal, '9', '2026-12-04')->assertSessionHasErrors(['from' => 'Razılaşma 05.12.2026 tarixində başlayır. Bundan əvvəlki günü yazmaq olmaz.']);
        $this->price($deal, '9', '2027-01-10')->assertSessionHasNoErrors();
        $this->price($deal, '9,5', '2027-01-10', who: 'finance')->assertSessionHasNoErrors();
        $this->assertSame([['05.12 8,00', '10.01 9,50'], 3], [$this->prices($deal), $deal->history()->count()]);
        // The price of today is the old one still. And the same once more changes nothing.
        $this->assertSame('8.0000', (string) $this->wages()->deals[$deal->id]->price);
        $this->price($deal, '9,50', '2027-01-10')->assertSessionHasNoErrors();
        $this->assertSame(3, $deal->history()->count());
        $page = $this->said($this->get(route('deals.show', $deal->id)));
        $this->assertStringContainsString('1 m² üçün: 8,00 AZN , 05.12.2026 tarixindən 1 m² üçün: 9,50 AZN , 10.01.2027 tarixindən', $page);
        $this->assertStringContainsString('10.01.2027 sonra dəyişdirilib 9,00 Director, 20.12.2026', $page);
        $this->leave($deal, '2026-12-19')->assertSessionHasNoErrors();
        $this->price($deal, '7', '2026-12-20')->assertSessionHasErrors(['from' => 'Razılaşmanın son günü 19.12.2026. Bundan sonrakı günü yazmaq olmaz.']);
        // Whoever begins next month has his price already.
        $later = $this->deal('Rauf', 'volume', '8', $this->plaster, ['starts_on' => '2027-01-05', 'quantity' => '100', 'job' => Deals::OTHER]);
        $this->assertSame(['8.0000', '800.00'], [(string) $this->wages()->deals[$later->id]->price, (string) Deals::agreed($this->wages()->deals[$later->id])]);
    }

    public function test_a_new_salary_begins_with_a_month(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-10']);
        $this->price($deal, '1800', '2026-12-15')->assertSessionHasErrors(['from' => 'Yeni maaş ayın birindən başlayır. Yazın: 01.12.2026 və ya 01.01.2027.']);
        $this->price($deal, '1800', '2027-01-01')->assertSessionHasNoErrors();
        // What was wrong from the first day on may be put right on that day.
        $this->price($deal, '1600', '2026-12-10')->assertSessionHasNoErrors();
        $this->assertSame(['10.12 1 600,00', '01.01 1 800,00'], $this->prices($deal));
    }

    /** 80 was typed instead of 8: 14 400 becomes 1 440, and the old one stays to be seen as cancelled. */
    public function test_a_slip_of_the_pen_in_a_price(): void
    {
        $deal = $this->deal('Elşən', 'volume', '80', $this->plaster);
        $this->accepted($this->plaster, '180', [$deal->id => '180']);
        $this->assertSame('14400.00', $this->owed($deal)[0]);
        $this->price($deal, '8', '2026-12-20', who: 'finance')->assertSessionHasErrors(['price' => 'Bu gündən sonra artıq 1 hesablama başqa qiymətlə yazılıb. Belə qiyməti rəhbər və ya layihə rəhbəri dəyişir.']);
        $page = route('deals.show', $deal->id);
        $form = fn (array $more = []) => ['price' => '8', 'from' => '2026-12-20', 'version' => $this->versionOf($page), ...$more];
        $why = 'Bu gündən sonra artıq 1 hesablama başqa qiymətlə yazılıb. Onlar ləğv ediləcək və yeni qiymətlə yenidən yazılacaq. Səbəbi yazın.';
        $this->switchTo('director')->get($page)->assertDontSee('name="reason"', false);
        // The page asks why, and what was typed is still there.
        $typed = $form();
        $this->from($page)->followingRedirects()->post(route('deals.price', $deal->id), $typed)->assertOk()->assertSee($why)->assertSee('name="reason"', false)->assertSee('name="price" type="text"  value="8"', false);
        $this->assertSame('14400.00', $this->owed($deal)[0]);
        $this->post(route('deals.price', $deal->id), $form(['reason' => '80 yox, 8 olmalı idi']))->assertSessionHasNoErrors()->assertSessionHas('success', 'Qiymət yazıldı. Yeni qiymətlə yenidən yazılan hesablamalar: 1.');
        $this->assertSame([['cancelled', '14400.00', 'Qiymət düzəldilib'], ['confirmed', '1440.00', null]], Accrual::orderBy('id')->get()->map(fn (Accrual $accrual) => [$accrual->status, $accrual->amount, $accrual->cancel_reason])->all());
        $this->assertSame([['1440.00', '0.00', '1440.00', '0.00'], ['20.12 8,00'], 2], [$this->owed($deal), $this->prices($deal), $deal->history()->count()]);
        $this->assertSame(['8.0000', 1], [(string) ($row = $this->wages()->deals[$deal->id])->price, $row->rates]);
        $this->get($page)->assertSee('Ləğv edilib')->assertSee('Səbəb: 80 yox, 8 olmalı idi');
        // Whoever writes why a price was wrong writes down prices, so the reason stands beside the price and nowhere else.
        $this->switchTo('foreman')->get($page)->assertSee('Səbəb: Qiymət düzəldilib')->assertDontSee('80 yox');
        $this->assertSame('Qiymət yazıldı: Elşən, Suvaq (B01-001), 20.12.2026 tarixindən. Yenidən yazılan hesablamalar: 1', LogEntry::latest('id')->value('text'));
    }

    /** 40 m² of the 18th were accrued at 8. On the 20th somebody writes that it is 9 from the 15th on: 360. */
    public function test_a_price_that_was_written_late(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '10', [$deal->id => '10'], 6);
        $report = $this->accepted($this->plaster, '40', [$deal->id => '40'], 2);
        $this->price($deal, '9', '2026-12-15', ['reason' => 'Gec yazılıb'])->assertSessionHasNoErrors();
        $say = fn (Accrual $accrual) => implode(' ', [$accrual->status, qty($accrual->quantity), $accrual->amount, $accrual->to_on->format('d.m'), $accrual->posted_on->format('d.m')]);
        $this->assertSame(['confirmed 10 80.00 14.12 14.12', 'cancelled 40 320.00 18.12 18.12', 'confirmed 40 360.00 18.12 20.12'], Accrual::orderBy('id')->get()->map($say)->all());
        // The new one belongs to the same report, so a correction still finds what it takes the place of.
        $this->assertSame([$report->id, 'confirmed'], array_values(Accrual::latest('id')->first()->only(['report_id', 'status'])));
    }

    /** No price is not zero. What has waited for it gets its sum, and a price of zero is a price. */
    public function test_work_that_waited_for_its_price(): void
    {
        $deal = $this->deal('Elşən', 'volume', null, $this->plaster, who: 'manager');
        $this->accepted($this->plaster, '10', [$deal->id => '10']);
        $this->assertSame([null, true], [Accrual::sole()->amount, $this->wages()->of($this->project->id)->isPart]);
        $this->switchTo('director')->get(route('deals.show', $deal->id))->assertSee('natamam: qiymət yazılmayıb')->assertSee('məlum deyil')
            // The price is what this page is for now: its form stands open, and its button is the only main one.
            ->assertSee('Qiyməti yaz</button>', false)->assertDontSee('Qiyməti dəyiş');
        $this->price($deal, '0', who: 'finance')->assertSessionHasNoErrors();
        $this->get(route('deals.show', $deal->id))->assertSee('Qiyməti dəyiş</summary>', false)->assertDontSee('Qiyməti yaz');
        $this->assertSame([['confirmed', '0.00'], false], [array_values(Accrual::sole()->only(['status', 'amount'])), $this->wages()->of($this->project->id)->isPart]);
    }

    /** The days of a month cannot be seen here, so the month is cancelled first. */
    public function test_the_price_of_a_confirmed_month(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-11-01']);
        $this->confirmSalaries('2026-11-01', unmarkedWorked: true);
        $this->price($deal, '1600', '2026-11-01', ['reason' => 'Səhv'])->assertSessionHasErrors(['price' => 'Əvvəl noyabr 2026 hesablamasını ləğv edin: Hesablama № '.Accrual::sole()->id.', Noyabr 2026. Sonra yeni qiyməti yazın və onu yenidən hesablayın.']);
        $this->price($deal, '1600', '2026-12-01')->assertSessionHasNoErrors();
        $gate = $this->deal('Elşən', 'fixed', '900');
        $this->accrue($gate, who: 'director');
        $this->price($gate, '1000', more: ['reason' => 'Səhv'])->assertSessionHasErrors('price');
        $this->assertSame(['20.12 900,00'], $this->prices($gate));
    }

    /** While nothing has been counted everything changes, afterwards only what does not touch the past. */
    public function test_what_can_be_changed_and_when(): void
    {
        $paint = $this->line('2', '200', more: ['name' => 'Boya']);
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '500']);
        $rauf = $this->performer('Rauf');
        $this->change($deal, ['performer_id' => $rauf->id, 'movqe' => (string) $paint->id, 'quantity' => '200', 'starts_on' => '2026-12-01', 'price' => '7'])->assertSessionHasNoErrors()->assertSessionHas('success', 'Razılaşma saxlanıldı.');
        $this->assertSame([$rauf->id, $paint->id, '200.0000', '2026-12-01', ['01.12 7,00']], [$deal->refresh()->performer_id, $deal->estimate_line_id, $deal->quantity, $deal->starts_on->format('Y-m-d'), $this->prices($deal)]);
        // So much for a metre says nothing about a day.
        $this->change($deal, ['nov' => 'gunluk'], 'manager')->assertSessionHasNoErrors();
        $this->assertSame(['day', null, null, null, []], [$deal->refresh()->kind, $deal->estimate_line_id, $deal->unit, $deal->job_id, $this->prices($deal)]);
        $this->change($deal, ['nov' => 'hecm', 'movqe' => (string) $this->plaster->id, 'unit' => 'm²', 'quantity' => '100', 'price' => '9'])->assertSessionHasNoErrors();
        // Whoever empties the box takes the price back: it is not known then, and the former one stays in the history.
        $this->change($deal, ['price' => ''])->assertSessionHasNoErrors();
        $this->assertSame([[], '9.0000', null, 0], [$this->prices($deal), $deal->history()->reorder('id')->pluck('price')->last(), ($row = $this->wages()->deals[$deal->id])->price, $row->rates]);
        $this->assertSame('Razılaşma dəyişdirildi: Rauf, Suvaq (B01-001)', LogEntry::latest('id')->value('text'));
        $this->change($deal, ['price' => '8'])->assertSessionHasNoErrors();
        $this->accepted($this->plaster, '60', [$deal->id => '60']);
        $page = $this->switchTo('manager')->get(route('deals.edit', $deal->id))->assertOk()->assertSee('burada yalnız bunlar dəyişir');
        foreach (['name="performer_id"', 'name="unit"', 'name="starts_on"', 'name="price"', '8,00', '480,00', '480.00'] as $gone) {
            $page->assertDontSee($gone, false);
        }
        $this->change($deal, ['performer_id' => $this->performer('Tural')->id, 'unit' => 'ədəd', 'nov' => 'ayliq', 'quantity' => '300', 'settled_quantity' => '20', 'responsible_id' => $this->people['manager']->id, 'ends_on' => '2026-12-31'], 'manager')->assertSessionHasNoErrors();
        $this->assertSame([$rauf->id, 'volume', 'm²', '300.0000', '20.0000', $this->people['manager']->id, '2026-12-31'], [$deal->refresh()->performer_id, $deal->kind, $deal->unit, $deal->quantity, $deal->settled_quantity, $deal->responsible_id, $deal->ends_on->format('Y-m-d')]);
        $this->change($deal, ['ends_on' => '2026-12-19'], 'manager')->assertSessionHasErrors(['ends_on' => '20.12.2026 tarixində hesabatda işi yazılıb. Son gün bundan əvvəl ola bilməz.']);
        $this->change($deal, ['ends_on' => '2026-11-30'], 'manager')->assertSessionHasErrors(['ends_on' => 'Son gün ilk gündən əvvəl ola bilməz: 01.12.2026.']);
    }

    /** 8 from the 1st and 9 from the 15th. If he begins earlier it is 8 from then on, and if he begins on the 18th there is only the 9. */
    public function test_the_first_day_moves_with_its_price(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->price($deal, '9', '2026-12-15')->assertSessionHasNoErrors();
        $this->change($deal, ['starts_on' => '2026-11-25'], 'manager')->assertSessionHasNoErrors();
        $this->assertSame(['25.11 8,00', '15.12 9,00'], $this->prices($deal));
        $this->change($deal, ['starts_on' => '2026-12-18'], 'manager')->assertSessionHasNoErrors();
        $this->assertSame(['18.12 9,00'], $this->prices($deal));
    }

    /** Nobody counts a day that belongs to no terms, so whoever changes them is told which box has left it out. */
    public function test_a_day_at_work_keeps_its_terms(): void
    {
        $deal = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-05', '2026-12-10');
        $why = fn (string $day) => "Elşən {$day} tarixində ərazidə qeyd olunub. Bu gün razılaşmanın günləri arasında qalmalıdır.";
        $this->change($deal, ['starts_on' => '2026-12-06'])->assertSessionHasErrors(['starts_on' => $why('05.12.2026')]);
        // One refusal names all of them.
        $all = fn (string $days) => "Elşən {$days} dekabr günlərində ərazidə qeyd olunub. Bu günlər razılaşmanın günləri arasında qalmalıdır.";
        $this->change($deal, ['ends_on' => '2026-12-08'])->assertSessionHasErrors(['ends_on' => $all('9, 10')]);
        $this->change($deal, ['performer_id' => $this->performer('Rauf')->id])->assertSessionHasErrors(['performer_id' => $all('5 – 10')]);
        $drop = fn () => $this->switchTo('director')->from(route('deals.show', $deal->id))->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => Deals::version($deal->refresh())]);
        $drop()->assertSessionHasErrors(['project' => 'Elşən 5 – 10 dekabr günlərində ərazidə qeyd olunub. Razılaşma səhvən yazılıbsa, aşağıda silinmə sualında bu günlərə də işarə qoyun. İşləyibsə, razılaşmanı silməyin, düzəldin.']);
        // He works by the metre in the same days, so they belong to somebody.
        $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $drop()->assertSessionHasNoErrors();
        // Five days: the 6th was a Sunday.
        $this->assertSame([1, 5], [Deal::count(), Attendance::count()]);
    }

    /** Terms are written from other pages as well, and those have no controller that has looked at everything before. */
    public function test_what_the_class_refuses_by_itself(): void
    {
        [$deals, $director] = [app(Deals::class), $this->people['director']];
        $gate = $this->arrived('Elşən');
        $this->switchTo('director');
        $terms = fn (string $kind, array $more = []) => ['whom' => ['name' => 'Rauf'], 'kind' => $kind, 'starts_on' => '2026-12-20', 'responsible_id' => null, 'form_key' => $this->key(), ...$more];
        $this->assertRefused('project', 'Əvvəlcə smetanın mövqeyini seçin.', fn () => $deals->create($this->project, $director, $terms('volume')));
        $this->assertRefused('project', 'Bu mövqe artıq smetada yoxdur. Başqa mövqe seçin.', fn () => $deals->create($this->project, $director, $terms('volume', ['estimate_line_id' => 999])));
        $this->assertRefused('ends_on', 'Son gün ilk gündən əvvəl ola bilməz: 20.12.2026.', fn () => $deals->create($this->project, $director, $terms('day', ['ends_on' => '2026-12-19'])));
        // Nobody of these has a card now.
        $this->assertSame(['Elşən'], Performer::pluck('name')->all());
        // Whoever has come through the gate stays who he is, and before there are terms there is nothing to pay for.
        $this->price($gate, '35')->assertSessionHasErrors(['project' => 'Əvvəlcə haqqın necə hesablandığını yazın.']);
        $deals->update($gate, $director, $terms('day', ['whom' => ['performer_id' => $this->performer('Tural')->id]]), fn () => null);
        $this->assertSame(['Elşən', 'day'], [$gate->refresh()->performer->name, $gate->kind]);
        // If they are written anew for him, the days on which he was there stay his as well.
        $came = $this->arrived('Vaqif', '2026-12-17');
        $this->mark($came, '2026-12-18', '2026-12-19');
        $this->assertRefused('ends_on', 'Vaqif 19.12.2026 tarixində ərazidə qeyd olunub. Bu gün razılaşmanın günləri arasında qalmalıdır.', fn () => $deals->create($this->project, $director, $terms('day', ['whom' => ['performer_id' => $came->performer_id], 'starts_on' => '2026-12-17', 'ends_on' => '2026-12-18'])));
        $this->assertNull($came->refresh()->kind);
        // A price is only written by whoever has the right to.
        $this->switchTo('manager');
        $silent = $deals->create($this->project, $this->people['manager'], $terms('fixed', ['title' => 'Darvaza', 'price' => '900', 'stages' => [['name' => 'Dirəklər', 'amount' => '900']]]));
        $this->assertSame([[], [null]], [$this->prices($silent), $silent->stages()->pluck('amount')->all()]);
    }

    /** A report that is only a draft may be sent tomorrow, so its terms are used. */
    public function test_terms_in_a_draft_are_used(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster);
        $this->assertFalse(Deals::isUsed($deal));
        $report = $this->report();
        $this->fill($report, [[$this->plaster, '10']]);
        $this->workedBy($report, [$deal->id => '0']);
        $this->assertTrue(Deals::isUsed($deal));
        $this->switchTo('director')->get(route('deals.show', $deal->id))->assertDontSee('Razılaşmanı sil');
        $this->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => Deals::version($deal)])->assertSessionHasErrors(['project' => 'Bu razılaşma üzrə hesabat, hesablama və ya ödəniş var, ona görə silinmir. İş bitibsə, son gününü yazın.']);
    }

    /** Money that was given in this project belongs to these terms, unless it came back. */
    public function test_a_payment_keeps_the_terms(): void
    {
        $deal = $this->deal('Elşən', 'day', '35');
        $bridge = tap($this->makeProject('Körpü'), fn ($project) => $project->members()->attach([$this->people['foreman']->id, $this->people['finance']->id]));
        $this->payPerformer($this->deal('Elşən', 'day', '35', project: $bridge), $bank = $this->account(), '70', isConfirmed: true);
        // What he got in another project says nothing about these terms.
        $this->assertFalse(Deals::isUsed($deal));
        $payment = $this->payPerformer($deal, $bank, '100', isConfirmed: true);
        $this->assertTrue(Deals::isUsed($deal));
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->assertFalse(Deals::isUsed($deal));
        $this->switchTo('director')->get(route('deals.show', $deal->id))->assertSee('Razılaşmanı sil');
        // Somebody has marked that he did not come. That goes along with the terms: without them nobody would ever look at it.
        $this->mark($deal, '2026-12-20', share: '0');
        $this->switchTo('director')->from(route('deals.show', $deal->id))->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => Deals::version($deal)])->assertRedirect(route('deals', $this->project->id))->assertSessionHas('success', 'Razılaşma silindi.');
        $this->assertSame([[$bridge->id], 1, 0], [Deal::pluck('project_id')->all(), Performer::count(), Attendance::count()]);
        // Pressed twice: that is just what was asked for.
        $this->delete(route('deals.drop', [$this->project->id, $deal->id]), ['version' => 'x'])->assertRedirect(route('deals', $this->project->id))->assertSessionHasNoErrors();
    }

    public function test_nobody_has_two_wages_for_a_day(): void
    {
        $salary = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $this->post_('Vaqif', 'day', '35', more: ['starts_on' => '2026-12-10'])->assertSessionHasErrors(['starts_on' => 'Bu günlərdə onun başqa razılaşması da var: Aylıq maaş, 01.12.2026 tarixindən. Bir gün üçün iki haqq yazılmır: başqa gün seçin və ya əvvəlkinin son gününü yazın.']);
        // Volume beside a salary is no second wage for the day.
        $this->deal('Vaqif', 'volume', '8', $this->plaster);
        $this->change($salary, ['ends_on' => '2026-12-12'])->assertSessionHasNoErrors();
        $this->deal('Vaqif', 'day', '35', more: ['starts_on' => '2026-12-13']);
        $this->change($salary, ['ends_on' => ''])->assertSessionHasErrors('ends_on');
        // The same as soon as something has been counted by them.
        $this->mark($salary, '2026-12-01', '2026-12-12');
        $this->assertSame(1, $this->confirmSalaries('2026-12-01')->done);
        $this->assertTrue(Deals::isUsed($salary));
        $why = 'Bu günlərdə onun başqa razılaşması da var: Günlük, 13.12.2026 tarixindən. Bir gün üçün iki haqq yazılmır: başqa gün seçin və ya əvvəlkinin son gününü yazın.';
        $this->change($salary, ['ends_on' => ''])->assertSessionHasErrors(['ends_on' => $why]);
        $this->change($salary, ['ends_on' => '2026-12-13'])->assertSessionHasErrors(['ends_on' => $why]);
        // In another project his days are counted there.
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['foreman']->id]);
        $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01'], project: $bridge);
        $this->assertSame(4, Deal::count());
    }

    /** "Eyni şərtlərlə daha biri": only the name is written. */
    public function test_the_same_terms_for_another_one(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '500', 'settled_quantity' => '100', 'title' => 'Daxili suvaq']);
        $form = ['kimi' => (string) $deal->id, 'name' => 'Rauf', 'starts_on' => '2026-12-20', 'form_key' => $this->key()];
        $page = route('deals.create', [$this->project->id, 'kimi' => $deal->id]);
        $this->get($page)->assertOk()->assertSee('Yalnız kim olduğunu yazın.')->assertDontSee('name="price"', false);
        $this->post($page, $form)->assertSessionHasNoErrors();
        $copy = Deal::latest('id')->first();
        $this->assertSame(['Rauf', 'volume', 'Daxili suvaq', $this->plaster->id, $deal->job_id, null, '0.0000', ['20.12 8,00']], [$copy->performer->name, $copy->kind, $copy->title, $copy->estimate_line_id, $copy->job_id, $copy->quantity, $copy->settled_quantity, $this->prices($copy)]);
        $this->assertSame('Rauf, Daxili suvaq (B01-001)', $copy->said());
        // Sent twice it is one. Another name on the same page is another man.
        $this->post($page, $form)->assertRedirect(route('deals.show', $copy->id))->assertSessionHas('warning', 'Bu razılaşma artıq yazılıb, təkrar yazılmadı.');
        $this->post($page, [...$form, 'name' => 'Tural'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([3, 3], [Deal::count(), Performer::count()]);
        // In another unit the volume is the limit, so it is his as well.
        $wiring = $this->line('2', '1', more: ['name' => 'Elektrik işləri', 'unit' => 'dəst', 'kind' => 'work']);
        $points = $this->deal('Elşən', 'volume', '5', $wiring, ['unit' => 'nöqtə', 'quantity' => '120']);
        $this->post(route('deals.create', $this->project->id), [...$form, 'kimi' => (string) $points->id, 'name' => 'Kamran', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame(['nöqtə', '120.0000', null], array_values(Deal::latest('id')->first()->only(['unit', 'quantity', 'job_id'])));
        $this->assertSame([true, false], array_map(fn (string $who) => array_key_exists('price', Deals::another($deal, $this->people[$who], '2026-12-20')), ['director', 'manager']));
        // Whoever does not write prices does not copy them, and does not learn that there is one.
        $this->switchTo('manager')->get($page)->assertDontSee('8,00');
        $this->post($page, [...$form, 'name' => 'Vaqif', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame([], $this->prices(Deal::latest('id')->first()));
        // Stages come along, a whole sum is his own.
        $gate = $this->deal('Beton Servis', 'fixed', '900', more: ['lines' => [['name' => 'Dirək', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        $this->post(route('deals.create', $this->project->id), [...$form, 'kimi' => (string) $gate->id, 'name' => 'Usta Əli', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame([['Dirək', '400.00'], ['Qapı', '500.00']], Deal::latest('id')->first()->stages->map(fn ($stage) => [$stage->name, $stage->amount])->all());
        $foreign = $this->deal('Elşən', 'day', '35', project: tap($this->makeProject('Körpü'), fn ($project) => $project->members()->attach([$this->people['foreman']->id])));
        $this->get(route('deals.create', [$this->project->id, 'kimi' => $foreign->id]))->assertNotFound();
        // Of somebody at the gate there is nothing to copy yet.
        $gate = $this->arrived('Orxan');
        $this->switchTo('director')->get(route('deals.create', [$this->project->id, 'kimi' => $gate->id]))->assertNotFound();
        $this->get(route('deals.create', [$this->project->id, 'kimi' => 'x']))->assertNotFound();
    }

    /** Whoever was written at the gate waits for his terms. They may be written whatever has happened since, and they begin on the day he came. */
    public function test_somebody_from_the_gate_gets_his_terms(): void
    {
        $deal = $this->arrived('Elşən', '2026-12-18');
        $this->payPerformer($deal, $this->account(), '50', isConfirmed: true);
        $this->switchTo('manager')->get(route('deals.show', $deal->id))->assertOk()->assertSee('Şərtlər yazılmayıb')->assertSee('Şərtləri yaz');
        $this->get(route('deals.create', $this->project->id))->assertSee('Şərtləri hələ yazılmayanlar')->assertSee(route('deals.edit', $deal->id));
        $this->get(route('deals.edit', $deal->id))->assertOk()->assertSee('Haqqı necə hesablanır?')->assertSee(e(route('deals.line', [$this->project->id, 'nov' => 'hecm', 'razilasma' => $deal->id])), false);
        $this->get(route('deals.edit', [$deal->id, 'nov' => 'gunluk']))->assertOk()->assertDontSee('name="name"', false)->assertSee('Elşən, usta');
        // Somebody else does not take his place, and his first day stays among the days.
        $this->change($deal, ['nov' => 'gunluk', 'performer_id' => $this->performer('Rauf')->id, 'starts_on' => '2026-12-19'])->assertSessionHasErrors(['starts_on' => 'Elşən 18.12.2026 tarixində ərazidə qeyd olunub. Bu gün razılaşmanın günləri arasında qalmalıdır.']);
        $this->change($deal, ['nov' => 'gunluk', 'performer_id' => $this->performer('Tural')->id, 'price' => '35'])->assertSessionHasNoErrors()->assertSessionHas('success', 'Razılaşma yazıldı.');
        $this->assertSame(['Elşən', 'day', ['18.12 35,00']], [$deal->refresh()->performer->name, $deal->kind, $this->prices($deal)]);
        // The manager does not look for him and simply writes the terms anew: they are the same ones.
        $second = $this->arrived('Vaqif', '2026-12-18');
        $this->post_('Vaqif', 'month', '1500')->assertRedirect(route('deals.show', $second->id))->assertSessionHas('success', 'Razılaşma yazıldı. Vaqif 18.12.2026 tarixindən ərazidədir, ona görə razılaşma o gündən başlayır.');
        $this->assertSame(['month', '2026-12-18', 2], [$second->refresh()->kind, $second->starts_on->format('Y-m-d'), Deal::count()]);
    }

    /** Whoever comes back to the same job has new terms for it. If the last day of the former ones is taken away, he would share the job with himself, and a report would ask about him twice. */
    public function test_nobody_has_two_parts_of_a_job(): void
    {
        $first = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '10', [$first->id => '10'], 10);
        $this->leave($first, '2026-12-12')->assertSessionHasNoErrors();
        $second = $this->deal('Elşən', 'volume', '9', $this->plaster, ['starts_on' => '2026-12-16', 'job' => (string) $first->id]);
        $why = 'Elşən: bu iş üzrə onunla artıq razılaşma var, 16.12.2026 tarixindən. Günlər üst-üstə düşməməlidir.';
        $this->change($first, ['ends_on' => ''])->assertSessionHasErrors(['ends_on' => $why]);
        $this->change($first, ['ends_on' => '2026-12-16'])->assertSessionHasErrors(['ends_on' => $why]);
        $this->change($first, ['ends_on' => '2026-12-15'])->assertSessionHasNoErrors();
        // Nothing has been counted by the second ones yet, so everything about them can be changed, but not that.
        $this->change($second, ['starts_on' => '2026-12-15'])->assertSessionHasErrors(['performer_id' => 'Elşən: bu iş üzrə onunla artıq razılaşma var, 01.12.2026 – 15.12.2026. Günlər üst-üstə düşməməlidir.']);
        // Another job on the same line is another matter.
        $this->change($second, ['starts_on' => '2026-12-15', 'job' => Deals::OTHER])->assertSessionHasNoErrors();
        $this->change($first, ['ends_on' => ''])->assertSessionHasNoErrors();
        $this->assertSame([$first->id, $second->id], [$first->refresh()->job_id, $second->refresh()->job_id]);
    }

    /** A crew has no salary. It has been written at the gate, so its form does not ask who it is, and the refusal has to stand where it is seen. */
    public function test_a_crew_from_the_gate_is_not_offered_a_salary(): void
    {
        $crew = $this->arrived($this->performer('Rəşadın dəstəsi', 'crew'), '2026-12-18');
        $man = $this->arrived('Vaqif', '2026-12-18');
        $this->switchTo('director')->get(route('deals.edit', $crew->id))->assertOk()->assertSee('Günlük')->assertDontSee('Aylıq maaş');
        $this->get(route('deals.edit', $man->id))->assertOk()->assertSee('Aylıq maaş');
        $page = route('deals.edit', [$crew->id, 'nov' => 'ayliq']);
        $form = ['nov' => 'ayliq', 'starts_on' => '2026-12-18', 'responsible_id' => (string) $this->people['foreman']->id, 'month_rule' => 'workdays', 'price' => '1500', 'version' => $this->versionOf($page)];
        $this->from($page)->followingRedirects()->put($page, $form)->assertOk()->assertSee('Aylıq maaş yalnız usta üçündür: Rəşadın dəstəsi siyahıda “Briqada” kimi yazılıb.');
        $this->assertNull($crew->refresh()->kind);
    }

    /** The manager has written other stages, and nobody has said yet what they cost. The same terms for somebody else wait for their price as well, instead of refusing something that has no box on that page. */
    public function test_the_same_terms_with_stages_that_have_no_sum(): void
    {
        $gate = $this->deal('Beton Servis', 'fixed', '900', more: ['lines' => [['name' => 'Dirək', 'amount' => '400'], ['name' => 'Qapı', 'amount' => '500']]]);
        $this->change($gate, ['lines' => [['name' => 'Dirək'], ['name' => 'Rəng']]], 'manager')->assertSessionHasNoErrors();
        $this->switchTo('director')->post(route('deals.create', $this->project->id), ['kimi' => (string) $gate->id, 'name' => 'Rauf', 'starts_on' => '2026-12-20', 'form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $copy = Deal::latest('id')->first();
        $this->assertSame(['Rauf', [], [['Dirək', null], ['Rəng', null]]], [$copy->performer->name, $this->prices($copy), $copy->stages->map(fn ($stage) => [$stage->name, $stage->amount])->all()]);
        $this->get(route('deals.show', $copy->id))->assertOk()->assertSee('Qiymət hələ yazılmayıb.');
    }

    /** Whose day it is, asked of the database and of the terms themselves: from the first day to the last one, and never if the project was closed before he began. */
    public function test_which_days_belong_to_the_terms(): void
    {
        $open = $this->deal('Elşən', 'day', '35', more: ['starts_on' => '2026-12-10']);
        $ended = $this->deal('Rauf', 'day', '35', more: ['starts_on' => '2026-12-10', 'ends_on' => '2026-12-12']);
        $this->deal('Tural', 'day', '35', more: ['starts_on' => '2026-12-11'])->forceFill(['ends_on' => '2026-12-09'])->save();
        foreach (['2026-12-09' => [], '2026-12-10' => [$open->id, $ended->id], '2026-12-11' => [$open->id, $ended->id], '2026-12-12' => [$open->id, $ended->id], '2026-12-13' => [$open->id]] as $day => $whose) {
            $this->assertSame($whose, Deal::inForce($day)->orderBy('id')->pluck('id')->all(), $day);
            // Whatever time of the day it is.
            $this->assertSame($whose, Deal::orderBy('id')->get()->filter(fn (Deal $deal) => $deal->isInForce(Carbon::parse("{$day} 15:30")))->pluck('id')->all(), $day);
        }
    }

    /** His last day is written into all his terms of the project, and it is not before the day he worked on. */
    public function test_leaving(): void
    {
        $salary = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $volume = $this->deal('Vaqif', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $this->mark($salary, '2026-12-16');
        $this->mark($salary, '2026-12-17', share: '0');
        $refused = fn (string $day, string $why) => $this->leave($salary, $day)->assertRedirect(route('deals.show', $salary->id).'#getdi')->assertSessionHasErrorsIn('getdi', ['day' => $why]);
        $refused('2026-12-15', 'Vaqif 16.12.2026 tarixində ərazidə qeyd olunub. İşləyibsə, son günü düzəldin. İşləməyibsə, aşağıda işarə qoyun.');
        $this->accepted($this->plaster, '10', [$volume->id => '10'], 2);
        $refused('2026-12-17', 'Vaqif 18.12.2026 tarixində hesabatda işi yazılıb. Son gün bundan əvvəl ola bilməz.');
        $refused('2026-12-21', 'Bu gün hələ gəlməyib. Son iş gününü yazın.');
        // A report that says that he did none of it does not hold him, nor does an accrual that was cancelled.
        $this->accepted($this->plaster, '10', [$volume->id => '0']);
        app(Accruing::class)->cancel($this->accrue($volume, '1'), $this->people['manager'], 'Səhv');
        $this->leave($salary, '2026-12-19')->assertSessionHasNoErrors()->assertSessionHas('success', 'İşdən çıxıb: Vaqif. Qayıtsa, yeni razılaşma yazılır.');
        $this->assertSame(['2026-12-19', '2026-12-19'], Deal::orderBy('id')->get()->map(fn (Deal $deal) => $deal->ends_on->format('Y-m-d'))->all());
        $this->leave($salary, '2026-12-19')->assertSessionHas('warning', 'Vaqif artıq işdən çıxıb.');
        // On the list he stands among those who have left. He comes back with new terms.
        $this->get(route('deals', $this->project->id))->assertSee('İşi bitənlər')->assertSee('İndi heç kim işləmir.');
        $back = $this->deal('Vaqif', 'month', '1800', more: ['starts_on' => '2026-12-20']);
        $this->get(route('deals', $this->project->id))->assertDontSee('İşi bitənlər');
        $this->get(route('deals.show', $back->id))->assertSee('İşləyir');
        // Today he is still here, and the page says that it is his last day.
        $this->leave($back)->assertSessionHasNoErrors();
        $this->get(route('deals.show', $back->id))->assertSee('Bu gün son iş günüdür')->assertDontSee('İşləyir');
        $this->get(route('deals', $this->project->id))->assertDontSee('İşi bitənlər');
    }

    /** What counts is the report that corrected the former one: there he has done nothing on the 19th. */
    public function test_leaving_after_a_correction(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $report = $this->accepted($this->plaster, '10', [$deal->id => '10'], 1);
        $this->leave($deal, '2026-12-18')->assertSessionHasErrorsIn('getdi', ['day' => 'Elşən 19.12.2026 tarixində hesabatda işi yazılıb. Son gün bundan əvvəl ola bilməz.']);
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Bunu başqası görüb'])->assertSessionHasNoErrors();
        $copy = DailyReport::where('corrects_id', $report->id)->sole();
        $this->workedBy($copy, [$deal->id => '0']);
        $this->post(route('reports.send', $copy->id))->assertSessionHasNoErrors();
        // As long as nobody has accepted the correction the former one counts.
        $this->leave($deal, '2026-12-18')->assertSessionHasErrorsIn('getdi', 'day');
        $this->approve($copy->refresh())->assertSessionHasNoErrors();
        $this->leave($deal, '2026-12-18')->assertSessionHasNoErrors();
        $this->assertSame('2026-12-18', $deal->refresh()->ends_on->format('Y-m-d'));
    }

    /** December was paid up to his last day. If that day moves, December would be paid for too few days, so somebody cancels it first. */
    public function test_a_month_that_was_paid_up_to_his_last_day(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $this->mark($deal, '2026-12-01', '2026-12-12');
        $this->leave($deal, '2026-12-12')->assertSessionHasNoErrors();
        $this->assertSame(1, $this->confirmSalaries('2026-12-01')->done);
        $why = 'Əvvəl dekabr 2026 hesablamasını ləğv edin: '.Accrual::sole()->title().'. O, 12.12.2026 tarixinə qədər hesablanıb.';
        foreach (['', '2026-12-15'] as $day) {
            $this->change($deal, ['ends_on' => $day])->assertSessionHasErrors(['ends_on' => $why]);
        }
        $this->change($deal, ['ends_on' => '2026-12-11'])->assertSessionHasErrors(['ends_on' => '12.12.2026 tarixində haqqı hesablanıb. Son gün bundan əvvəl ola bilməz.']);
        app(Accruing::class)->cancel(Accrual::sole(), $this->people['director'], 'Hələ işləyir');
        $this->change($deal, ['ends_on' => ''])->assertSessionHasNoErrors();
        $this->assertNull($deal->refresh()->ends_on);
    }

    /** From the day a project is closed nobody works there. It is opened again, and nobody has come back by that. */
    public function test_closing_the_project_ends_the_terms(): void
    {
        $now = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01']);
        $later = $this->deal('Rauf', 'day', '35', more: ['starts_on' => '2027-01-10']);
        $gone = $this->deal('Tural', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->leave($gone, '2026-12-05')->assertSessionHasNoErrors();
        // His last day was agreed on beforehand, and the project is closed before it.
        $this->deal('Vaqif', 'day', '35', more: ['starts_on' => '2026-12-01', 'ends_on' => '2027-02-28']);
        $asked = 'Davam edən razılaşmalara son gün kimi bu gün yazılacaq. Layihə yenidən açılsa, bu günü hər razılaşmada özünüz silməli olacaqsınız.';
        $this->switchTo('director')->get(route('projects.show', [$this->project->id, 'bagla' => 1]))->assertSee($asked);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame(['2026-12-20', '2026-12-20', '2026-12-05', '2026-12-20'], Deal::orderBy('id')->get()->map(fn (Deal $deal) => $deal->ends_on->format('Y-m-d'))->all());
        $this->assertSame(['işə başlamayıb', true, false], [$later->refresh()->days(), $later->hasEnded(), $this->wages()->of($this->project->id)->isPart]);
        // What is closed can be read, and nothing in it changes. Nobody works there any more, not even on the day on which it was closed.
        $this->switchTo('director')->get(route('deals', $this->project->id))->assertOk()->assertDontSee('Razılaşma yaz')->assertSee('İndi heç kim işləmir.')->assertSeeInOrder(['İşi bitənlər', 'Elşən', 'Rauf', 'Tural']);
        $this->get(route('deals.show', $now->id))->assertOk()->assertSee('Bitib')->assertDontSee('İşləyir')->assertDontSee('Düzəliş et')->assertDontSee('Qiyməti dəyiş')->assertDontSee('İşdən çıxıb');
        $home = route('projects.show', $this->project->id);
        foreach ([['get', route('deals.create', $this->project->id)], ['post', route('deals.create', $this->project->id)], ['get', route('deals.line', $this->project->id)], ['get', route('deals.edit', $now->id)], ['put', route('deals.edit', $now->id)], ['post', route('deals.price', $now->id)], ['post', route('deals.leave', $now->id)], ['delete', route('deals.drop', [$this->project->id, $now->id])]] as [$how, $url]) {
            $this->{$how}($url)->assertRedirect($home)->assertSessionHas('warning');
        }
        $this->reopenProject()->assertSessionHasNoErrors()->assertSessionHas('success', 'Layihə yenidən açıldı. Layihə bağlananda bütün razılaşmalar bitib: kim hələ işləyirsə, onun razılaşmasını açın, “Düzəliş et” düyməsini basın və son günü silin.');
        $this->assertSame(0, Deal::whereNull('ends_on')->count());
        $this->get(route('projects.show', [$this->project->id, 'bagla' => 1]))->assertDontSee($asked);
        // Just that is done, for somebody at work and for somebody who was to begin later.
        foreach ([$now, $later] as $deal) {
            $this->switchTo('director')->get(route('deals.show', $deal->id))->assertSee('Düzəliş et');
            $this->change($deal, ['ends_on' => ''])->assertSessionHasNoErrors();
            $this->assertNull($deal->refresh()->ends_on);
        }
        $this->closeProject()->assertSessionHasNoErrors();
        $this->reopenProject()->assertSessionHasNoErrors();
        // For whoever was at work this is the last day, and Rauf has none at all.
        $this->get(route('deals', $this->project->id))->assertSeeInOrder(['İşləyənlər', 'Elşən', 'Vaqif', 'İşi bitənlər', 'Rauf', 'Tural']);
        // Rauf never began, so his former terms have no day that new ones could meet.
        $this->deal('Rauf', 'day', '40', more: ['starts_on' => '2026-12-15']);
        $this->assertSame(1, Deal::whereNull('ends_on')->count());
    }

    public function test_a_foreign_project_is_not_there(): void
    {
        $deal = $this->deal('Elşən', 'day', '35');
        $this->project->members()->detach($this->people['manager']);
        $this->switchTo('manager');
        foreach ([['get', route('deals', $this->project->id)], ['get', route('deals.create', $this->project->id)], ['post', route('deals.create', $this->project->id)], ['get', route('deals.line', $this->project->id)], ['get', route('deals.show', $deal->id)], ['get', route('deals.edit', $deal->id)], ['put', route('deals.edit', $deal->id)], ['post', route('deals.leave', $deal->id)], ['delete', route('deals.drop', [$this->project->id, $deal->id])]] as [$how, $url]) {
            $this->{$how}($url)->assertNotFound();
        }
        $this->project->members()->detach($this->people['finance']);
        $this->switchTo('finance')->post(route('deals.price', $deal->id), ['price' => '40'])->assertNotFound();
        $this->assertSame(1, Deal::count());
    }

    /** A new version of the estimate leaves the line out. Whoever has terms for it keeps it, and the page that compares says so. */
    public function test_a_line_with_terms_stays_in_the_estimate(): void
    {
        $line = $this->line('9', '100', more: ['name' => 'Köhnə iş', 'kind' => 'work']);
        $this->deal('Elşən', 'volume', '8', $line);
        $this->assertSame(['razılaşma'], Estimates::operations([$line->id])[$line->id] ?? []);
        // Only the work of it is in the invoice of a supplier, so no material has come and the line may be called a work.
        $facade = $this->line('10', '100', more: ['name' => 'Fasad']);
        $row = $this->invoice([[$facade, '10', '3']])->lines()->sole();
        $this->assertSame(['invoys'], Estimates::operations([$facade->id])[$facade->id]);
        $row->forceFill(['is_labour' => true])->save();
        $this->assertSame(['montaj'], Estimates::operations([$facade->id])[$facade->id]);
        $this->assertSame([], array_intersect(['montaj', 'razılaşma', 'hesablama'], Estimates::WITH_MATERIAL));
        // A pay that was divided names its lines as long as it counts.
        $paint = $this->line('11', '100', more: ['name' => 'Boya', 'kind' => 'work']);
        $accrual = $this->accrue($this->deal('Rauf', 'fixed', '900'), who: 'director');
        app(Accruing::class)->divide($accrual, $this->people['director'], [['estimate_line_id' => $paint->id, 'amount' => '400']], Accruing::version($accrual));
        $this->assertSame(['hesablama'], Estimates::operations([$paint->id])[$paint->id] ?? []);
        app(Accruing::class)->cancel($accrual, $this->people['director'], 'Səhv');
        $this->assertSame([], Estimates::operations([$paint->id])[$paint->id] ?? []);
    }

    /** Two of everything: no relation is asked for one by one. */
    public function test_the_list_asks_the_database_as_often_with_many_as_with_few(): void
    {
        $count = function (): int {
            $asked = 0;
            DB::listen(function () use (&$asked) {
                $asked++;
            });
            $this->switchTo('director')->get(route('deals', $this->project->id))->assertOk();

            return $asked;
        };
        $this->deal('Usta 1', 'volume', '8', $this->plaster);
        $this->deal('Usta 2', 'day', '35');
        $few = $count();
        foreach (range(3, 8) as $at) {
            $this->deal("Usta {$at}", 'volume', '8', $this->plaster, ['job' => Deals::OTHER]);
            $this->deal("Usta {$at}", 'day', '35');
        }
        $this->assertSame($few, $count());
    }

    /** Whoever sees purchase prices finds what the estimate says about the work beside every box of its price. Nobody else does. */
    public function test_the_price_of_the_estimate_stands_beside_the_box(): void
    {
        $this->plaster->forceFill(['labor_price' => '7.5'])->save();
        $deal = $this->deal('Elşən', 'volume', line: $this->plaster);
        $text = 'Smetada bu işin qiyməti: 7,50 AZN, 1 m² üçün.';
        $pages = [route('deals.create', [$this->project->id, 'nov' => 'hecm', 'movqe' => $this->plaster->ref()]), route('deals.show', $deal->id)];
        foreach (['director' => true, 'finance' => false] as $who => $sees) {
            foreach ($who === 'finance' ? [$pages[1]] : $pages as $page) {
                $this->assertSame($sees, str_contains($this->said($this->switchTo($who)->get($page)->assertOk()), $text), "{$who}: {$page}");
            }
        }
    }

    /** 800 are agreed for one work, and for the other one nobody has written a price: the total is not all of it, and the page says so. */
    public function test_a_total_that_is_not_all_of_it(): void
    {
        $known = $this->deal('Elşən', 'volume', '8', $this->plaster, ['quantity' => '100']);
        $row = fn () => $this->said($this->switchTo('finance')->get(route('deals', $this->project->id))->assertOk());
        $this->assertStringContainsString('800,00 0,00 0,00 0,00 0,00', $row());
        $gate = $this->deal('Elşən', 'fixed', who: 'manager');
        $this->assertStringContainsString('800,00 natamam 0,00 0,00 0,00 0,00', $row());
        $this->price($gate, '900')->assertSessionHasNoErrors();
        $this->assertStringContainsString(str_replace("\u{00A0}", ' ', azn('1700')).' 0,00 0,00 0,00 0,00', $row());
        // A sum that nobody can mean stays unknown when a report is approved, and then nobody knows either what all of it comes to.
        $large = $this->deal('Rauf', 'volume', '99999999', $this->plaster, ['quantity' => '99999999', 'job' => Deals::OTHER]);
        $this->accepted($this->plaster, '99999999', [$large->id => '99999999']);
        $this->assertSame([1, null], [$this->wages()->deals[$large->id]->unpriced, Deals::agreed($this->wages()->deals[$large->id])]);
        $this->assertSame('800.00', (string) Deals::agreed($this->wages()->deals[$known->id]));
    }

    /** What nobody has the right to write does not come in by a request of one's own. */
    public function test_a_price_of_somebody_who_may_not_write_one(): void
    {
        $deal = $this->deal('Elşən', 'day', '35', who: 'manager');
        $this->assertSame([], $this->prices($deal));
        $this->price($deal, '35', who: 'manager')->assertForbidden();
        $this->change($deal, ['price' => '35'], 'manager')->assertSessionHasNoErrors();
        $this->assertSame([], $this->prices($deal));
        // A manager who sees costs writes it.
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->price($deal, '35', who: 'manager')->assertSessionHasNoErrors();
        $this->assertSame(['20.12 35,00'], $this->prices($deal));
        $this->mark($deal, '2026-12-20');
        $this->assertSame(1, Attendance::count());
    }

    /** One man was written down twice and marked twice. The needless terms go with their days, but only if somebody has seen the days and agreed. */
    public function test_terms_that_were_marked_by_mistake_go_with_their_days(): void
    {
        $needless = $this->arrived('Vüqar', '2026-11-27');
        $this->mark($needless, '2026-11-28', '2026-12-19');
        $true = $this->deal('Vüqar Nəbiyev', 'day', '40', more: ['starts_on' => '2026-11-27']);
        $this->mark($true, '2026-11-27', '2026-12-19');
        $url = route('deals.show', $needless->id);
        $label = 'Onun qeyd olunan günləri də silinsin: 27 – 30 noyabr; 1 – 19 dekabr';
        $page = $this->switchTo('manager')->press($url, 'Bəli, sil', looks: true)->assertSee('Vüqar 27 – 30 noyabr; 1 – 19 dekabr günlərində ərazidə qeyd olunub. Razılaşma səhvən yazılıbsa, aşağıda silinmə sualında bu günlərə də işarə qoyun.')->assertSee($label);
        $box = $this->pageOf($page)->query('//details[@id="sil" and @open]//input[@name="taken"]')->item(0);
        $this->assertSame([false, 40], [$box->hasAttribute('checked'), Attendance::count()]);
        // In the meantime the foreman has marked one day more: the tick was not about that one.
        $this->mark($needless, '2026-12-20');
        $drop = fn (string $taken) => $this->from($url)->delete(route('deals.drop', [$this->project->id, $needless->id]), ['version' => Deals::version($needless->refresh()), 'taken' => $taken]);
        $drop($box->getAttribute('value'))->assertSessionHasErrors('project');
        Attendance::where('work_date', '>=', '2026-12-20')->delete();
        $drop($box->getAttribute('value'))->assertSessionHasNoErrors();
        $this->assertSame([[$true->id], 20], [Deal::pluck('id')->all(), Attendance::where('performer_id', $true->performer_id)->count()]);
        $this->assertSame([0, 1], [Attendance::where('performer_id', $needless->performer_id)->count(), LogEntry::where('text', 'like', 'Razılaşma silindi: Vüqar%Qeyd olunan günləri də silindi: 27 – 30 noyabr; 1 – 19 dekabr')->count()]);
        // Nobody marked him, so nothing is asked.
        $this->switchTo('manager')->get(route('deals.show', $this->deal('Rauf', 'day', '40')->id))->assertSee('Razılaşmanı sil')->assertDontSee('name="taken"', false);
    }

    /** Beside accepted work that nobody had terms for stands the link to the form, and the form begins with the first of those days. */
    public function test_terms_for_work_that_was_accepted_before(): void
    {
        $this->deal('Samir', 'fixed', '100', more: ['title' => 'Darvaza', 'starts_on' => '2026-12-01']);
        $this->accepted($this->plaster, '60', daysAgo: 5);
        $this->accepted($this->plaster, '40', daysAgo: 3);
        $page = $this->switchTo('director')->get(route('deals', $this->project->id));
        $link = $this->pageOf($page)->query('//*[@id="sertsiz"]//a[.="Razılaşma yaz"]')->item(0)->getAttribute('href');
        $this->press($link, 'Razılaşmanı yaz', ['name' => 'Elşən', 'price' => '8'])->assertSessionHasNoErrors();
        $deal = Deal::latest('id')->first();
        $this->assertSame(['2026-12-15', '100'], [$deal->starts_on->format('Y-m-d'), (string) $this->wages()->jobs[$deal->job_id]->left->strippedOfTrailingZeros()]);
        // An address that somebody has broken proposes today.
        foreach (['gun=2026-02-31', 'gun=abc', 'gun='] as $broken) {
            $this->get(preg_replace('/gun=[^&]*/', $broken, $link))->assertOk()->assertSee('value="2026-12-20"', false);
        }
    }

    /** Whether the installation in an invoice is the same work decides how much is left for him, so that is the one orange button. */
    public function test_the_question_about_an_invoice_comes_before_the_pay(): void
    {
        $this->accepted($this->plaster, '60', daysAgo: 5);
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-10']);
        $url = route('deals.show', $deal->id);
        $button = '<a class="btn" href="'.route('accruals.create', $deal->id).'">Hesabla</a>';
        $quiet = str_replace('"btn"', '"btn quiet"', $button);
        $this->switchTo('manager')->get($url)->assertSee($button, false);
        $invoice = $this->invoice([[$this->line('2', '100', more: ['name' => 'Daş']), '10', '5']], ['total' => '250'], post: false);
        $this->addMontage($invoice, $this->plaster, '20', '10');
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->switchTo('manager')->get($url)->assertSee($quiet, false)->assertSee('<button class="btn ">Cavabı yaz</button>', false);
        $this->press($url, 'Cavabı yaz', ['answer' => 'other'])->assertSessionHasNoErrors();
        $this->get($url)->assertSee($button, false);
    }

    /** 500 are ahead, and nothing is accepted yet: "Qalır: 0" beside it would say that nothing is left. */
    public function test_nothing_is_said_of_the_reports_before_there_are_any(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->plaster, ['starts_on' => '2026-12-01', 'quantity' => '500']);
        $show = fn () => $this->said($this->switchTo('manager')->get(route('deals.show', $deal->id))->assertOk());
        $this->assertStringContainsString('İşin qalan hissəsi 500 m²', $show());
        $this->assertStringNotContainsString('Qalır', $show());
        $this->accepted($this->plaster, '60');
        $this->assertStringContainsString('Hesabatlarda qəbul edilib: 60 m². Qalır: 60 m².', $show());
    }

    /** The ordinary way to small letters breaks the Turkish İ. */
    public function test_no_letter_is_broken_in_the_way_a_month_is_counted(): void
    {
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-12-01']);
        $this->assertStringContainsString('Aylıq maaş, iş günləri üzrə', $this->said($this->switchTo('manager')->get(route('deals.show', $deal->id))));
    }
}
