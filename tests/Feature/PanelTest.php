<?php

namespace Tests\Feature;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Support\Control\Panel;
use App\Support\Money\Debts;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** The director's panel: every figure opens the operations it is made of, and they add up to it. */
class PanelTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    private EstimateLine $roof;

    private EstimateLine $paint;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->roof = $this->line('1', '100', more: ['sale_price' => '22']);
        $this->paint = $this->line('2', '50', more: ['name' => 'Boya', 'unit' => 'kq', 'sale_price' => '10', 'purchase_price' => null]);
    }

    /** What the page shows: the figure and the value of every row. */
    private function page(string $figure, ?Project $project = null): array
    {
        $html = $this->switchTo('director')->get(route('panel.show', [($project ?? $this->project)->id, $figure]))->assertOk()->getContent();
        preg_match('/<dd>(.*?)<\/dd>/s', $html, $top);
        preg_match_all('/class="row".*?<strong>(.*?)<\/strong>.*?(?:<b>(.*?)<\/b>)?<\/(?:a|div)>\s*(?=<(?:a|div) class="row"|<\/div>)/s', $html, $rows, PREG_SET_ORDER);

        return [$this->text($top[1]), array_map(fn (array $row) => trim($this->text($row[1]).' '.$this->text($row[2] ?? '')), $rows)];
    }

    private function text(string $html): string
    {
        return trim(preg_replace('/\s+/u', ' ', str_replace("\u{00A0}", ' ', html_entity_decode(strip_tags($html)))));
    }

    /** It is in neither of the two sums: nobody has signed it yet. */
    public function test_what_may_still_change_the_contract_stands_beside_it(): void
    {
        $this->signed(['amount' => '2200']);
        foreach (['deciding' => '1000', 'counting' => '70'] as $status => $amount) {
            $this->changeAsked()->forceFill(['status' => $status, 'amount' => $amount, 'days' => 2])->save();
        }
        // 110 of 100 m² are done: 10 at 22 that nobody has agreed to pay for.
        $this->approve($this->reported([[$this->roof, '110']]))->assertSessionHasNoErrors();
        $this->assertStringContainsString('2 200,00təsdiqlənsə +1 000,00+2 iş günühesablanır: 1razılaşdırılmamış iş: 220,00', $this->text($this->switchTo('director')->get(route('panel'))->assertOk()->assertSee(route('changes', $this->project->id))->getContent()));
        $result = fn () => $this->text($this->get(route('projects.result', $this->project->id))->assertOk()->getContent());
        $this->assertStringContainsString('Müqavilə, indiki məbləğ 2 200,00', $page = $result());
        $this->assertStringContainsString('Gözləyən dəyişikliklər: təsdiqlənsə +1 000,00 AZN. Bu məbləğ nəticəyə daxil deyil. Dəyişikliklərə bax', $page);
        $this->assertStringNotContainsString('nəticə düzgün olmaya bilər', $page);
        DB::table('contracts')->update(['vat' => Estimate::VAT[array_key_last(Estimate::VAT)]]);
        DB::table('estimates')->update(['vat' => Estimate::VAT[array_key_first(Estimate::VAT)]]);
        $this->assertStringContainsString('nəticə düzgün olmaya bilər', $result());
    }

    public function test_without_a_contract_its_place_is_taken_by_the_sum_of_the_estimates_and_opens_them(): void
    {
        [$estimates, $settled] = [route('projects.show', $this->project->id).'#smetalar', route('summary.customers', ['layihe' => $this->project->id])];
        $panel = $this->switchTo('director')->get(route('panel'))->assertOk()->assertSee($estimates);
        $this->assertStringContainsString('2 700,00smeta üzrə', $this->text($panel->getContent()));
        $this->assertStringContainsString('Smetaların satışı (müqavilə yoxdur) 2 700,00', $said = $this->text($this->get(route('projects.result', $this->project->id))->assertOk()->assertSee($estimates)->getContent()));
        $this->assertStringContainsString('Faktiki maya dəyəri 0,00', $said);
        $this->assertStringContainsString('2 700,00 AZN', $this->text(str($this->get(route('projects.show', $this->project->id))->assertOk()->getContent())->after('id="smetalar"')->before('</section>')->toString()));
        $this->signed(['amount' => '2200']);
        $this->switchTo('director')->get(route('panel'))->assertOk()->assertDontSee($estimates)->assertSee($settled);
        $this->get(route('projects.result', $this->project->id))->assertOk()->assertDontSee($estimates)->assertSee($settled);
    }

    public function test_what_should_be_done_by_now_stands_below_what_is_done(): void
    {
        DB::table('estimate_lines')->where('id', $this->paint->id)->update(['removed_in' => 2]);
        // Ten working days, eight of them until today: 55 of 100 m².
        $this->inForce($this->roof, '68.75', '2026-12-15', '2026-12-25');
        $this->approve($this->reported([[$this->roof, '40']]))->assertSessionHasNoErrors();
        $panel = fn () => $this->text($this->switchTo('director')->get(route('panel'))->assertOk()->getContent());
        $page = fn () => $this->text($this->switchTo('director')->get(route('panel.show', [$this->project->id, 'icra']))->assertOk()->getContent());
        $this->assertStringContainsString('40% plan üzrə 55%', $panel());
        $this->assertStringContainsString('Qrafik üzrə bu günə 55% görülməlidir.', $said = $page());
        $this->assertStringNotContainsString('Qrafikdə olmayan', $said);
        // Nobody has planned the paint. It makes both figures smaller, so it has to be said.
        DB::table('estimate_lines')->where('id', $this->paint->id)->update(['removed_in' => null]);
        $this->assertStringContainsString('32,6% plan üzrə 44,8%', $panel());
        $this->assertStringContainsString('Qrafikdə olmayan mövqelər: 1, satışı 500,00 AZN. Onlar bu faizdə nəzərə alınmayıb.', $page());
        // Nothing is expected of a building that has been handed over.
        DB::table('projects')->where('id', $this->project->id)->update(['status' => 'handed']);
        $this->assertStringNotContainsString('plan üzrə', $panel());
        $this->assertStringNotContainsString('Qrafik', $page());
    }

    private function assertAddsUp(Project $project): void
    {
        $panel = new Panel($project);
        foreach (Panel::PAGES as $what) {
            [$name, $rows] = [Panel::FIGURES[$what], $panel->behind($what)];
            $sum = Debts::sum($rows->map(fn (array $row) => $row['value'] ?? null)->filter());
            match ($what) {
                'icra' => $this->assertTrue($sum->isEqualTo($panel->progress()->done), $name),
                'gecikme' => $this->assertCount($panel->figure($what), $rows, $name),
                default => $this->assertTrue($sum->isEqualTo($panel->figure($what)), "{$name}: {$sum} and {$panel->figure($what)}"),
            };
        }
    }

    public function test_every_figure_is_the_sum_of_the_operations_behind_it(): void
    {
        // A second estimate with a line that has to be rounded: 3 × 0,335 = 1,005.
        $more = Estimate::create(['project_id' => $this->project->id, 'number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        EstimateLine::forceCreate([...$this->roof->only(['site_id', 'section', 'kind', 'unit']), 'estimate_id' => $more->id, 'position' => 1, 'seq' => '1', 'name' => 'Mismar', 'quantity' => '3', 'sale_price' => '0.335']);
        // 40 of the roof bought at 10, 20 of them used. 10 of the paint came without a price, 5 of them used.
        $this->receive($this->ordered($this->roof, '40', '10'), '40');
        $this->bring($this->paint, '10');
        $this->move($this->roof, 'ver', '30')->assertSessionHasNoErrors();
        $this->move($this->paint, 'ver', '5')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$this->roof, '60'], [$this->paint, '25']], [[$this->roof, '20'], [$this->paint, '5']], daysAgo: 2))->assertSessionHasNoErrors();
        // 110 of 100: the estimate counts no more than 100.
        $this->approve($this->reported([[$this->roof, '50']], daysAgo: 1))->assertSessionHasNoErrors();
        [$bank, $yesterday] = [$this->account(), ['dated_on' => '2026-12-10', 'due_on' => '2026-12-22', 'number' => 'A-1']];
        $first = $this->invoice([[$this->roof, '40', '10']], $yesterday);
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['finance']);
        $second = $this->invoice([[$this->roof, '6', '10'], [$this->line('1', '50', project: $other), '4', '10']], ['number' => 'A-2']);
        $this->paid($bank, '150', ["{$first->id}-{$this->project->id}" => '150']);
        $this->reverse($this->paid($bank, '70', ["{$first->id}-{$this->project->id}" => '70']))->assertSessionHasNoErrors();
        $this->switchTo('finance')->post(route('expenses.pay', $this->spend('30')->id), ['account_id' => $bank->id, 'amount' => '30', 'happened_on' => '2026-12-23', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->spend('25.50', ['payee' => 'Yanacaq MMC']);
        $this->post(route('expenses.cancel', $this->spend('99')->id), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->income($bank, '1000');
        $this->reverse($this->income($bank, '500'))->assertSessionHasNoErrors();

        // (100 × 22 + 25 × 10) of (100 × 22 + 50 × 10 + 1,01)
        [$percent, $done] = $this->page('icra');
        $this->assertSame(['90,7%', ['B01-001 Dam örtüyü 2 200,00', 'B01-002 Boya 250,00']], [$percent, $done]);
        $this->get(route('panel.show', [$this->project->id, 'icra']))->assertSee('görülüb: 110 m²')->assertSeeInOrder(['Hesabatlar:', '21.12.2026: 60', '22.12.2026: 50'])->assertSeeInOrder(['Görülən iş, AZN', "2\u{00A0}450,00", "2\u{00A0}701,01"]);
        // The other figures lead to the reports, and there stands the same sum.
        $report = fn (string $what, array $more = []) => $this->said($this->switchTo('director')->get((new Panel($this->project->fresh()))->url($what).($more ? '&'.http_build_query($more) : ''))->assertOk());
        $this->assertStringContainsString('Material 200,00 natamam', $costs = $report('maya'));
        $this->assertStringContainsString('Cəmi, AZN 255,50 natamam', $costs);
        $this->assertMatchesRegularExpression('/Cəmi, AZN 200,00 natamam .* B01-002 Boya 5 kq məlum deyil B01-001 Dam örtüyü 20 m² 200,00 /u', $report('maya', ['nov' => 'material']));
        [$paid, $rows] = $this->page('odenilib');
        $this->assertSame('180,00', $paid);
        $this->assertSame([' 30,00', '150,00'], array_map(fn (string $row) => substr($row, -6), $rows));
        [$owed, $rows] = $this->page('borc');
        // Both invoices and the expense that nobody has paid yet.
        $this->assertSame('335,50', $owed);
        $this->assertSame([' 250,00', ' 60,00', ' 25,50'], array_map(fn (string $row) => strrchr($row, ' '), $rows));
        $this->assertStringContainsString('Sifarişçi MMC, müqavilə yazılmayıb 1 000,00 Daxilolma 23.12.2026, Aralıq ödəniş 1 000,00', $report('daxilolma'));
        // The invoice of the 22nd is late, the one without a date is not.
        [$late, $rows] = $this->page('gecikme');
        $this->assertSame(['1', 1], [$late, count($rows)]);
        $this->assertAddsUp($this->project);
        $this->assertAddsUp($other);

        // The same figures on the panel itself, and each of them leads to its operations.
        $page = $this->get(route('panel'))->assertOk();
        foreach (['90,7%', "2\u{00A0}701,01", '255,50', '180,00', '335,50', "1\u{00A0}000,00"] as $figure) {
            $page->assertSee($figure);
        }
        foreach (array_keys(Panel::FIGURES) as $what) {
            $page->assertSee((new Panel($this->project->fresh()))->url($what));
        }
        $this->assertSame('40,00', $this->page('borc', $other)[0]);
        $this->assertSame(['100.00', '40.00'], [(string) $second->total, (string) (new Panel($other))->money()->owed]);
    }

    public function test_a_price_known_only_in_part_is_said_with_the_figure(): void
    {
        $this->bring($this->roof, '10', '5');
        $this->move($this->roof, 'ver', '4')->assertSessionHasNoErrors();
        $this->useOnSite($this->roof, '4');
        $cell = fn () => $this->text(explode('</a>', explode('"'.e((new Panel($this->project->fresh()))->url('maya')).'">', $this->switchTo('director')->get(route('panel'))->assertOk()->getContent(), 2)[1], 2)[0]);
        $report = fn (string $kind = '') => $this->said($this->get(route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun', 'nov' => $kind]))->assertOk());
        $this->assertSame('20,00', $cell());
        foreach (['', 'material'] as $kind) {
            $this->assertStringNotContainsString('natamam', $report($kind));
        }
        $this->bring($this->roof, '10');
        $this->assertSame('20,00 natamam', $cell());
        $this->assertStringContainsString('Cəmi, AZN 20,00 natamam', $all = $report());
        $this->assertStringContainsString('Material 20,00 natamam', $all);
        $this->assertStringContainsString('B01-001 Dam örtüyü 4 m² 20,00 natamam', $report('material'));
        $this->get(route('panel.show', [$this->project->id, 'odenilib']))->assertDontSee('məlum deyil');
    }

    public function test_a_corrected_report_is_counted_once(): void
    {
        $report = $this->reported([[$this->roof, '60']]);
        $this->approve($report)->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('reports.correct', $report->id), ['reason' => 'Səhv ölçü'])->assertSessionHasNoErrors();
        $new = $report->corrections()->sole();
        $this->post(route('reports.work', $new->id), ['movqe' => $this->roof->ref(), 'quantity' => '50']);
        $this->assertAddsUp($this->project);
        $this->assertSame('1 320,00', substr($this->page('icra')[1][0], -8));
        $this->switchTo('foreman')->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new)->assertSessionHasNoErrors();
        $this->assertSame(['40,7%', ['B01-001 Dam örtüyü 1 100,00']], $this->page('icra'));
        $this->get(route('panel.show', [$this->project->id, 'icra']))->assertSee(route('reports.show', $new->id))->assertDontSee(route('reports.show', $report->id));
        $this->assertAddsUp($this->project);
    }

    public function test_what_should_have_happened_already(): void
    {
        $this->travelTo('2026-12-10 10:00');
        $this->task(more: ['title' => 'Hasarı boya', 'due_on' => '2026-12-20']);
        $this->task(more: ['title' => 'Vaxtı var', 'due_on' => '2026-12-23']);
        $line = $this->decided($this->roof, '10');
        $this->buy([[$line, '10', '10']], ['expected_on' => '2026-12-21']);
        $this->project->update(['ends_on' => '2026-12-22']);
        $this->travelTo('2026-12-23 10:00');
        [$count, $rows] = $this->page('gecikme');
        $this->assertSame('3', $count);
        $this->assertSame(['Layihənin bitmə tarixi keçib', 'Tapşırıq: Hasarı boya, Foreman', 'Təchizatçıya sifariş № 1, Metal MMC'], $rows);
        $this->get(route('panel.show', [$this->project->id, 'gecikme']))->assertSee('Son tarix: 20.12.2026')->assertSee('Material gəlməli idi: 21.12.2026')->assertSee('Bitməli idi: 22.12.2026');
        // Handed over, the project is over in time or not, but the rest is still waited for.
        $this->project->update(['status' => 'handed']);
        $this->assertSame('2', $this->page('gecikme')[0]);
        $this->project->update(['status' => 'closed']);
        $this->assertSame(['0', []], $this->page('gecikme'));
    }

    /** Nobody has agreed to it yet, so no figure counts it in: neither the sum of the contract nor the percent. It stands below that sum, and leads to the list of the changes. */
    public function test_what_waits_to_be_agreed_to_and_what_was_done_without_it(): void
    {
        $empty = $this->makeProject('Bağça');
        $cell = function (Project $project): string {
            $row = collect(explode('<tr>', $this->switchTo('director')->get(route('panel'))->assertOk()->getContent()))->first(fn (string $row) => str_contains($row, "\">{$project->name}</a>"));
            preg_match('~<a href="'.preg_quote(route('changes', $project->id), '~').'">(.*?)</a>~s', explode('</td>', explode('data-l="Müqavilə"', $row, 2)[1], 2)[0], $found);

            return $this->said($found[1] ?? '');
        };
        $this->approve($this->reported([[$this->roof, '80']], daysAgo: 2))->assertSessionHasNoErrors();
        $this->approve($this->reported([[$this->roof, '25']], daysAgo: 1))->assertSessionHasNoErrors();
        // Without a contract nobody has agreed to anything, and the estimate itself is put right.
        $this->assertSame(['', ''], [$cell($this->project), $cell($empty)]);
        $this->signed(['amount' => '2700']);
        $figures = fn () => array_map(fn (string $what) => (string) (new Panel($this->project->fresh()))->figure($what), ['icra', 'muqavile']);
        $before = $figures();
        // 5 × 22
        $this->assertSame('razılaşdırılmamış iş: 110,00', $cell($this->project));

        // Only what somebody stands behind has a sum and days, the others are counted.
        $change = $this->changeForwarded($this->changeDays($this->changeRow($this->changeAsked(), $this->paint, '50'), 3));
        $this->changeAsked();
        $this->changeAsked();
        $this->assertSame('təsdiqlənsə +500,00 +3 iş günü hesablanır: 2 razılaşdırılmamış iş: 110,00', $cell($this->project));
        $this->assertSame($before, $figures());
        // Sent to the customer, it still waits.
        $this->mayAgree('customer');
        $this->changeSent($change);
        $this->assertStringStartsWith('təsdiqlənsə +500,00 +3 iş günü', $cell($this->project));
        $this->pressApprove($this->changeAnswered($change->answers()->sole()))->assertSessionHas('success');
        $this->assertSame('hesablanır: 2 razılaşdırılmamış iş: 110,00', $cell($this->project));
        $this->assertNotSame($before, $figures());

        // A request that changes no sum and no days is still one that waits.
        $free = $this->changeAsked();
        $this->changeNew($free, 'Örtük lenti', '20', '0');
        $this->changeForwarded($free);
        $this->assertStringStartsWith('qərar gözləyir: 1 hesablanır: 2', $cell($this->project));
        // Of something without a price nobody knows how much it is.
        $this->approve($this->reported([[$this->line('9', '10', more: ['sale_price' => null]), '12']]))->assertSessionHasNoErrors();
        $this->assertStringEndsWith('razılaşdırılmamış iş: 110,00 natamam', $cell($this->project));
        $this->roof->forceFill(['quantity' => '105'])->save();
        $this->assertStringEndsWith('razılaşdırılmamış iş: qiymət yoxdur', $cell($this->project));
        $this->assertSame('', $cell($empty));
    }

    /** In five years a project has thousands of payments. A page shows fifty of them and reads no others. */
    public function test_a_page_of_payments_reads_only_what_it_shows(): void
    {
        [$bank, $deal] = [$this->account(), $this->deal('Vaqif', 'day', '35')];
        foreach (range(1, 60) as $at) {
            $payment = $this->payPerformer($deal, $bank, (string) $at, ['happened_on' => $at > 30 ? '2026-12-23' : '2026-12-22'], isConfirmed: true);
        }
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->switchTo('director')->get(route('home'));
        $read = 0;
        MoneyOperation::retrieved(function () use (&$read): void {
            $read++;
        });
        [$paid, $rows] = $this->page('odenilib');
        $this->assertSame([azn('1770'), 50, 50], [str_replace(' ', "\u{00A0}", $paid), $read, count($rows)]);
        // The last day first, and on one day the last one written.
        $names = array_map(fn (string $row) => substr($row, strpos($row, 'Vaqif')), $rows);
        $this->assertSame(['Vaqif 59,00', 'Vaqif 31,00', 'Vaqif 30,00', 'Vaqif 10,00'], [$names[0], $names[28], $names[29], $names[49]]);
        $this->get(route('panel.show', [$this->project->id, 'odenilib', 'sehife' => 2]))->assertOk()->assertSee('22.12.2026, Avans')->assertSee('<b>9,00</b>', false)->assertSee('<b>1,00</b>', false)->assertDontSee('<b>10,00</b>', false);
    }

    public function test_an_empty_project_and_closed_projects(): void
    {
        $empty = Project::create(['name' => 'Boş layihə', 'customer_id' => $this->project->customer_id, 'status' => 'closed']);
        $this->switchTo('director')->get(route('panel'))->assertSee('Məktəb')->assertDontSee('Boş layihə')->assertSee('Bağlanmış layihələr: 1');
        $this->get(route('panel', ['hal' => 'bagli']))->assertSee('Boş layihə')->assertDontSee('Məktəb')->assertSee('hesablanmır');
        foreach (Panel::PAGES as $what) {
            $this->assertSame([], $this->page($what, $empty)[1], $what);
        }
        $this->project->update(['status' => 'closed']);
        $this->get(route('panel'))->assertSee('Açıq layihə yoxdur');
        $this->get(route('panel.show', [$this->project->id, 'mənfəət']))->assertNotFound();
        $this->get(route('panel.show', [999, 'borc']))->assertNotFound();
        $this->assertTrue((new Panel($empty))->figure('borc')->isEqualTo(BigDecimal::zero()));
    }
}
