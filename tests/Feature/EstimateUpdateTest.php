<?php

namespace Tests\Feature;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ImportDraft;
use App\Models\LogEntry;
use App\Models\MaterialRequestLine;
use App\Models\PriceChange;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Support\Estimate\Estimates;
use App\Support\Estimate\Totals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** A corrected file for an estimate that is here already: what it changes is shown first, and nothing that was done gets lost. */
class EstimateUpdateTest extends TestCase
{
    use BuildsProject, ChecksChanges, MakesWorkbook, RefreshDatabase;

    /** What the lines of the other tests say, in the order of the template. */
    private const ROW = ['section' => 'Dam işləri', 'name' => 'Dam örtüyü', 'spec' => null, 'kind' => 'İş və material', 'unit' => 'm²', 'quantity' => '500', 'sale_price' => '22', 'purchase_price' => '12', 'labor_price' => '5', 'sum' => null, 'note' => null];

    private Estimate $estimate;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->estimate = $this->project->estimates()->sole();
    }

    private function row(string $seq, string $quantity = '500', array $more = [], string $site = 'B01'): array
    {
        return array_values(['seq' => $seq, 'site' => $site, ...self::ROW, 'quantity' => $quantity, ...$more]);
    }

    private function url(?Estimate $estimate = null): string
    {
        return route('estimates.compare', ($estimate ?? $this->estimate)->id);
    }

    private function load(array|UploadedFile $file, ?Estimate $estimate = null, string $who = 'estimator'): TestResponse
    {
        $estimate ??= $this->estimate;

        return $this->switchTo($who)->post(route('estimates.renew', $estimate->id), ['file' => is_array($file) ? $this->workbook($file, $estimate->number) : $file]);
    }

    /** Loads the file and returns what the comparison says, without tags. */
    private function compared(array|UploadedFile $file, ?Estimate $estimate = null): string
    {
        $this->load($file, $estimate)->assertSessionHasNoErrors()->assertRedirect($this->url($estimate));

        return $this->said($this->get($this->url($estimate))->assertOk());
    }

    /** One list of the comparison: deyisen, nomre, yeni or cixan. */
    private function listed(string $list, ?Estimate $estimate = null): string
    {
        $page = $this->get($this->url($estimate))->assertOk()->getContent();

        return $this->said(strip_tags(explode('</section>', explode("<section id=\"{$list}\"", $page, 2)[1] ?? '', 2)[0], '<td><tr><span><option>'));
    }

    /** Presses "save" on the comparison as it is shown. */
    private function keep(array $more = [], ?Estimate $estimate = null): TestResponse
    {
        return $this->post($this->url($estimate), ['action' => 'save', 'version' => $this->versionOf($this->url($estimate)), ...$more]);
    }

    private function renewed(array|UploadedFile $file, array $more = [], ?Estimate $estimate = null): void
    {
        $this->load($file, $estimate)->assertSessionHasNoErrors();
        $this->keep($more, $estimate)->assertSessionHasNoErrors()->assertRedirect(route('estimates.show', ($estimate ?? $this->estimate)->id));
        ($estimate ?? $this->estimate)->refresh();
    }

    /** @return array<string, string> code => quantity of the lines that are in the estimate now */
    private function present(?Estimate $estimate = null): array
    {
        return ($estimate ?? $this->estimate)->lines()->with('site')->get()->mapWithKeys(fn (EstimateLine $line) => [$line->code() => qty($line->quantity)])->all();
    }

    /** The row of the file that stands for this name, as the form counts them. */
    private function choice(string $name, ?Estimate $estimate = null): int
    {
        $rows = ImportDraft::where('estimate_id', ($estimate ?? $this->estimate)->id)->sole()->data['rows'];

        return array_search($name, array_column($rows, 'name'), true);
    }

    public function test_a_line_with_another_number_keeps_what_was_asked_for_and_received(): void
    {
        $line = $this->line('014', '500');
        $order = $this->ordered($line, '500', '12');
        $this->receive($order, '300');

        $page = $this->compared([$this->row('020', '520')]);
        $this->assertStringContainsString('Dəyişən 0 Yeni nömrə 1 Yeni 0 Çıxarılan 0 Dəyişmir 0', $page);
        $this->assertStringContainsString('B01-014 → B01-020 Dam örtüyü', $this->listed('nomre'));
        $this->assertStringContainsString('Miqdar: 500 → 520 m² (+20)', $this->listed('nomre'));
        // 20 × 22
        $this->assertStringContainsString('Satış dəyəri, indi 11 000,00 AZN Yeni versiyada 11 440,00 AZN Fərq +440,00 AZN', $page);
        $this->assertSame(['B01-014' => '500'], $this->present(), 'Nothing changes before the button is pressed.');

        $this->keep()->assertRedirect(route('estimates.show', $this->estimate->id))->assertSessionHas('success', 'Versiya 2 saxlanıldı. Dəyişən: 0, nömrəsi dəyişən: 1, yeni: 0, çıxarılan: 0.');
        $this->assertSame([['B01-020' => '520'], $line->id], [$this->present(), $this->estimate->lines()->sole()->id]);
        // The request, the order and the receipt speak of the same line under its new code.
        $this->assertSame($line->id, MaterialRequestLine::sole()->estimate_line_id);
        $this->switchTo('storekeeper');
        foreach ([route('requests.show', MaterialRequestLine::sole()->request_id), route('orders.show', $order->id), route('receipts.show', $order->receipts()->sole()->id), route('stock.item', [$this->project->id, $line->id])] as $url) {
            $this->get($url)->assertOk()->assertSee('B01-020')->assertDontSee('B01-014');
        }
        $need = $this->need($line->refresh());
        $this->assertNumbers(['520', '300', '200', '20'], [$need->plan, $need->onHand, $need->onWay, $need->toBuy()]);
    }

    public function test_a_new_and_a_removed_line_stand_apart_and_the_former_version_keeps_its_numbers(): void
    {
        [$roof, $brick] = [$this->line('1', '100'), $this->line('2', '4000', more: ['name' => 'Kərpic', 'unit' => 'ədəd', 'sale_price' => '1', 'purchase_price' => '0.5', 'labor_price' => '0'])];
        $this->ask($brick, '1000');
        Storage::put($this->estimate->file, 'the first file');

        $page = $this->compared([$this->row('1', '120'), $this->row('3', '8', ['name' => 'Qapı', 'unit' => 'dəst', 'sale_price' => '450', 'purchase_price' => null])]);
        $this->assertStringContainsString('Dəyişən 1 Yeni nömrə 0 Yeni 1 Çıxarılan 1 Dəyişmir 0', $page);
        // Nobody has written yet what has changed and why.
        $this->get($this->url())->assertSee('id="note" name="note" type="text"  value=""', false);
        $this->assertStringContainsString('B01-001 Dam örtüyü Dam işləri Miqdar: 100 → 120 m² (+20)', $this->listed('deyisen'));
        $this->assertStringContainsString('B01-003 Qapı Dam işləri 8 dəst 450,00', $this->listed('yeni'));
        $this->assertStringContainsString('B01-002 Kərpic Dam işləri 4 000 ədəd sifariş', $this->listed('cixan'));
        // Another unit: the door cannot be the former brick, so nothing is offered to choose.
        $this->assertStringNotContainsString('hansı mövqedir', $page);

        $this->keep(['note' => 'Sifarişçi kərpici ləğv etdi', 'dated_on' => '2026-12-22'])->assertSessionHasNoErrors();
        $this->assertSame(['B01-001' => '120', 'B01-003' => '8'], $this->present());
        $this->assertSame([2, '2026-12-22', 'Sifarişçi kərpici ləğv etdi'], [$this->estimate->refresh()->version, $this->estimate->dated_on->format('Y-m-d'), $this->estimate->note]);
        $now = $this->said($this->get(route('estimates.show', $this->estimate->id))->assertOk());
        // 120 × 22 + 8 × 450; the door has no purchase price, so the cost is 120 × 17
        foreach (['Yüklədi: Estimator', 'Versiya 2, yenilənmiş smeta, 23.12.2026', 'Nə dəyişib: Sifarişçi kərpici ləğv etdi', '6 240,00 AZN', '2 040,00 AZN', 'Smetadan çıxarılan mövqelər', 'B01-002 Kərpic 4 000 ədəd. Versiya 2 ilə çıxarılıb'] as $text) {
            $this->assertStringContainsString($text, $now, $text);
        }
        $former = $this->said($this->get(route('estimates.version', [$this->estimate->id, 1]))->assertOk()->assertDontSee('Qapı')->assertDontSee('Çıxarılıb'));
        // 100 × 22 + 4000 × 1 and 100 × 17 + 4000 × 0,5
        foreach (['Bu, əvvəlki smetadır', '100 m²', '4 000 ədəd', '6 200,00 AZN', '3 700,00 AZN'] as $text) {
            $this->assertStringContainsString($text, $former, $text);
        }
        // Each version has its own file.
        $this->assertSame('the first file', $this->get(route('estimates.file', [$this->estimate->id, 1]))->assertOk()->streamedContent());
        $this->assertStringStartsWith('PK', $this->get(route('estimates.file', $this->estimate->id))->assertOk()->streamedContent());
        $this->get(route('estimates.file', [$this->estimate->id, 7]))->assertNotFound();
        $this->assertSame([0, []], [ImportDraft::count(), Storage::allFiles('drafts')]);
    }

    /** Whoever has chosen one line reads by which version of the estimate its quantity goes, and what the first one had. The lists stay as short as they were. */
    public function test_where_a_line_is_chosen_the_version_is_named_and_what_the_first_one_had(): void
    {
        [$roof, $brick, $paint] = [$this->line('14', '500'), $this->line('15', '4000', more: ['name' => 'Kərpic']), $this->line('16', '300', more: ['name' => 'Boya'])];
        $this->ask($paint, '10');
        $form = fn (EstimateLine $line) => route('requests.create', [$this->project->id, 'movqe' => $line->ref()]);
        // As long as there is one version there is nothing to tell apart.
        $this->assertStringContainsString('B01-014 Smeta S-1, Dam işləri Smeta üzrə 500 m²', $this->said($this->switchTo('foreman')->get($form($roof))->assertDontSee('ersiya')));

        $this->renewed([$this->row('14', '450'), $this->row('15', '4000', ['name' => 'Kərpic']), $this->row('17', '30', ['name' => 'Novça'])]);
        $new = $this->estimate->lines()->where('seq', '17')->sole();
        $chosen = ['movqe' => $roof->ref()];
        [$receipt, $report, $drawing] = [$this->startReceipt(null), $this->report(), $this->drawing()];
        foreach ([
            'foreman' => [$form($roof), route('reports.work', [$report->id, ...$chosen]), route('stock.item', [$this->project->id, $roof->ref()])], 'storekeeper' => [route('receipts.line', [$receipt->id, ...$chosen])],
            'manager' => [route('approvals.create', [$this->project->id, ...$chosen]), route('approvals.rule', [$this->project->id, ...$chosen]), route('drawings.line', [$drawing->id, ...$chosen]), route('schedule.create', [$this->project->id, ...$chosen])],
        ] as $who => $urls) {
            foreach ($urls as $url) {
                $this->assertStringContainsString('Smeta S-1, versiya 2, Dam işləri', $this->said($this->switchTo($who)->get($url)->assertOk()), "{$who}, {$url}");
            }
        }
        $this->switchTo('foreman')->get(route('requests.create', $this->project->id))->assertOk()->assertSee('Smeta S-1, Dam işləri')->assertDontSee('ersiya');

        foreach ([['foreman', $form($roof)], ['storekeeper', route('receipts.line', [$receipt->id, ...$chosen])], ['director', route('stock.item', [$this->project->id, $roof->ref()])]] as [$who, $url]) {
            $this->assertStringContainsString('İlkin smetada 500 m² Smeta üzrə 450 m²', $this->said($this->switchTo($who)->get($url)->assertOk()), $url);
        }
        $this->assertStringContainsString('İlkin smetada yox idi Smeta üzrə 30 m²', $this->said($this->switchTo('foreman')->get($form($new))));
        $this->assertStringContainsString('Smeta S-1, versiya 2, Dam işləri Smeta üzrə 4 000 m²', $this->said($this->get($form($brick))->assertDontSee('İlkin smetada')));
        $gone = $this->said($this->get(route('stock.item', [$this->project->id, $paint->ref()]))->assertOk());
        $this->assertStringContainsString('Smeta S-1, versiya 2, Dam işləri, smetadan çıxarılıb', $gone);
        $this->assertStringContainsString('İlkin smetada 300 m² Smeta üzrə 0 m²', $gone);

        // As much as at first again: there is nothing to say about it, whatever stood in between. What came with the second version was not there at first in the third one either.
        $this->renewed([$this->row('14', '500'), $this->row('15', '4000', ['name' => 'Kərpic']), $this->row('17', '40', ['name' => 'Novça'])]);
        $this->assertStringContainsString('Smeta S-1, versiya 3, Dam işləri Smeta üzrə 500 m²', $this->said($this->switchTo('foreman')->get($form($roof))->assertDontSee('İlkin smetada')));
        $this->assertStringContainsString('İlkin smetada yox idi Smeta üzrə 40 m²', $this->said($this->get($form($new))));
    }

    /** Two lines are chosen at once, and both go by the present version. What was written down before may be older than it, so there no version is named. */
    public function test_both_ends_of_a_transfer_name_the_version_while_they_are_chosen(): void
    {
        [$from, $to] = [$this->line('14', '500'), $this->line('14', '300', 'B02')];
        $this->bring($from, '100');
        $form = route('transfers.create', [$this->project->id, $from->ref(), 'hara' => 'B02', 'movqe' => $to->ref()]);
        $ends = fn (string $url, string $estimate) => $this->assertMatchesRegularExpression("/Haradan Bina B01 B01-014 Dam örtüyü ?, {$estimate}, Dam işləri Haraya Bina B02 B02-014 Dam örtüyü ?, {$estimate}, Dam işləri/u", $this->said($this->switchTo('manager')->get($url)->assertOk()));
        $ends($form, 'Smeta S-1');
        $transfer = $this->give($from, $to, '10');
        $this->renewed([$this->row('14', '450'), $this->row('14', '300', site: 'B02')]);
        $ends($form, 'Smeta S-1, versiya 2');
        $ends(route('transfers.show', $transfer->id), 'Smeta S-1');
    }

    public function test_the_same_line_is_recognised_however_it_is_written(): void
    {
        [$roof, $tile, $far] = [$this->line('014', '10'), $this->line('15', '20', more: ['name' => 'Kirəmit', 'unit' => 'ədəd']), $this->line('14', '30', 'B02')];
        $this->renewed([
            $this->row('14', '10', ['name' => 'DAM  ORTUYU.', 'unit' => 'm2']),
            // Another building: not the line that was in B01, although everything else is the same.
            $this->row('15', '20', ['name' => 'Kirəmit', 'unit' => 'ədəd'], 'B02'),
            $this->row('14', '31', site: 'B02'),
        ]);
        $lines = $this->estimate->lines()->with('site')->get();
        $this->assertSame([$roof->id, $far->id], [$lines[0]->id, $lines[2]->id]);
        $this->assertSame([['B01-014', 'DAM ORTUYU.', 'm2'], ['B02-015', 'Kirəmit', 'ədəd'], ['B02-014', 'Dam örtüyü', 'm²']], $lines->map(fn (EstimateLine $line) => [$line->code(), $line->name, $line->unit])->all());
        $this->assertSame([[$tile->id], 2], [$this->estimate->removedLines()->pluck('id')->all(), $tile->refresh()->removed_in]);
    }

    public function test_equal_lines_wait_for_a_person(): void
    {
        [$first, $second] = [$this->line('1', '10'), $this->line('2', '20')];
        $asked = $this->ask($second, '5');
        // Three rows for two lines, and neither a number nor a quantity says which is which.
        $page = $this->compared([$this->row('11', '15'), $this->row('12', '25'), $this->row('13', '35'), $this->row('14', '7', ['name' => 'Şüşə', 'unit' => 'ədəd'])]);
        $this->assertStringContainsString('Yeni nömrə 0 Yeni 4 Çıxarılan 2', $page);
        $this->assertStringContainsString('3 yeni mövqe əvvəlkilərdən biri ola bilər', $page);
        $this->assertSame(3, substr_count($page, 'Bu, əvvəlki hansı mövqedir?'));

        // The same former line cannot be two rows, and somebody else's line cannot be any.
        $foreign = $this->line('1', '5', project: $this->makeProject('Bağça'));
        $this->from($this->url())->post($this->url(), ['action' => 'link', 'links' => ['0' => $first->id, '1' => $first->id]])->assertSessionHasErrors(['links.0', 'links.1']);
        foreach ([$foreign->id, '99999999', 'x', '-1'] as $wrong) {
            $this->post($this->url(), ['action' => 'link', 'links' => ['0' => $wrong]]);
            $this->assertSame([], array_filter(ImportDraft::sole()->data['links'] ?? []), $wrong);
        }
        $this->followingRedirects()->from($this->url())->post($this->url(), ['action' => 'link', 'links' => ['0' => $foreign->id]])->assertSee('Bu mövqe artıq dəyişib. Yenidən seçin.')->assertSee('Qırmızı xanaları düzəldin.');

        // What has just been chosen is shown before it is saved.
        $answer = $this->post($this->url(), ['action' => 'save', 'version' => $this->versionOf($this->url()), 'note' => 'Nömrələr dəyişib', 'links' => ['0' => '0', '1' => (string) $second->id]]);
        $answer->assertRedirect($this->url())->assertSessionHas('warning')->assertSessionHasInput('note', 'Nömrələr dəyişib');
        $this->assertSame(1, $this->estimate->refresh()->version);
        $this->assertStringContainsString('B01-002 → B01-012', $this->listed('nomre'));
        $this->keep()->assertSessionHas('success', 'Versiya 2 saxlanıldı. Dəyişən: 0, nömrəsi dəyişən: 1, yeni: 3, çıxarılan: 1.');
        $this->assertSame(['B01-012', 'B01-001'], [$second->refresh()->load('site')->code(), $first->refresh()->load('site')->code()]);
        $this->assertSame([$second->id, true], [$asked->refresh()->estimate_line_id, $first->isRemoved()]);
    }

    public function test_one_name_with_different_marks_keeps_its_own_papers_and_prices(): void
    {
        $pipe = fn (string $mark, string $price) => ['name' => 'Boru', 'unit' => 'm', 'spec' => $mark, 'sale_price' => $price];
        [$small, $middle, $big] = [$this->line('1', '100', more: $pipe('Ø20', '10')), $this->line('2', '100', more: $pipe('Ø25', '14')), $this->line('3', '100', more: $pipe('Ø32', '20'))];
        $this->bring($small, '40');
        // 100 × 10 + 100 × 14 + 100 × 20
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['amount' => '4400']))->assertSessionHasNoErrors();
        // A thinner pipe is put in above, and every number below it moves on. The pipe itself has to be agreed on first.
        $rows = [$this->row('1', '10', $pipe('Ø16', '8')), $this->row('2', '100', $pipe('Ø20', '10')), $this->row('3', '100', $pipe('ø25', '14')), $this->row('4', '100', $pipe('Ø32', '20'))];
        $this->changeApproved($this->changeFromFile($rows));
        $this->assertSame(['1' => 'Ø20', '2' => 'Ø25', '3' => 'Ø32', '4' => 'Ø16'], $this->estimate->lines()->pluck('spec', 'seq')->all());
        $this->renewed($rows);
        $this->assertSame(['Ø16' => '8.0000', 'Ø20' => '10.0000', 'ø25' => '14.0000', 'Ø32' => '20.0000'], $this->estimate->lines()->pluck('sale_price', 'spec')->all());
        $this->assertSame([$small->id, $middle->id, $big->id], $this->estimate->lines()->where('spec', '!=', 'Ø16')->pluck('id')->all());
        $this->assertNumbers(['40', '4480'], [$this->stock($small->refresh())->at('stock'), Totals::of($this->project)->sale]);

        // The first ones go away: it is they that are shown, and not those that had their numbers.
        $page = $this->compared([$this->row('1', '100', $pipe('Ø25', '14')), $this->row('2', '100', $pipe('Ø32', '20'))]);
        $this->assertStringContainsString('Yeni nömrə 2 Yeni 0 Çıxarılan 2', $page);
        $this->assertStringContainsString('B01-001 Boru Dam işləri, Ø16 10 m yoxdur Smetadan çıxır B01-002 Boru Dam işləri, Ø20 100 m qəbul Smetadan çıxır', $this->listed('cixan'));
        // Their marks say which is which, so nobody is called to look, but whoever wants can choose.
        $this->assertStringNotContainsString('smetada təkrarlanır', $page);
        $this->assertStringContainsString('B01-003 → B01-001 Boru Dam işləri, Ø25 Bu, əvvəlki hansı mövqedir?', $this->listed('nomre'));
    }

    public function test_one_name_in_two_sections_or_for_work_and_material_is_told_apart(): void
    {
        $plaster = fn (string $section, string $kind, ?string $purchase, string $labor) => ['name' => 'Suvaq', 'section' => $section, 'kind' => $kind, 'purchase_price' => $purchase, 'labor_price' => $labor];
        $lines = [
            $this->line('1', '100', more: $plaster('Fasad', 'work', null, '5')), $this->line('2', '100', more: $plaster('Fasad', 'material', '12', '0')),
            $this->line('3', '300', more: $plaster('Daxili', 'work', null, '4')),
        ];
        $this->bring($lines[1], '40');
        // 100 × 5 + 100 × 12 + 300 × 4 and 10 × (1 + 1) of what is new above them
        $this->assertSame('2900.00', (string) Totals::of($this->project)->cost);
        $page = $this->compared([
            $this->row('1', '10', ['name' => 'Astar', 'purchase_price' => '1', 'labor_price' => '1']), $this->row('2', '100', $plaster('Fasad', 'İş', null, '5')),
            $this->row('3', '100', $plaster('Fasad', 'Material', '12', '0')), $this->row('4', '300', $plaster('Daxili', 'İş', null, '4')),
        ]);
        $this->assertStringContainsString('Dəyişən 0 Yeni nömrə 3 Yeni 1 Çıxarılan 0', $page);
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame(['2', '3', '4'], array_map(fn (EstimateLine $line) => $line->refresh()->seq, $lines));
        $this->assertSame('2920.00', (string) Totals::of($this->project)->cost);
        $this->assertNumbers(['40'], [$this->stock($lines[1])->at('stock')]);
    }

    public function test_twins_are_told_apart_by_quantity_and_order_and_a_person_is_asked_to_look(): void
    {
        [$first, $second, $zero, $plain] = [$this->line('1', '100'), $this->line('2', '300'), $this->line('014', '100', 'B02'), $this->line('14', '7', 'B02')];
        $this->ask($second, '50');
        $page = $this->compared([$this->row('1', '50'), $this->row('2', '100'), $this->row('3', '300'), $this->row('14', '7', site: 'B02'), $this->row('014', '100', site: 'B02')]);
        // "014" and "14" are two numbers when both of them are here.
        $this->assertStringContainsString('Dəyişən 0 Yeni nömrə 2 Yeni 1 Çıxarılan 0 Dəyişmir 2', $page);
        $this->assertStringContainsString('2 mövqenin adı smetada təkrarlanır, sistem onları nömrəsinə və miqdarına görə tapıb', $page);
        $list = $this->listed('nomre');
        $this->assertStringContainsString('B01-001 → B01-002', $list);
        $this->assertStringContainsString('Yeni mövqedir B01-002 Dam örtüyü, 300 m² B01-001 Dam örtüyü, 100 m² (indi B01-002 ilə bağlıdır)', $list);

        // Two of them change places in one go.
        $this->post($this->url(), ['action' => 'link', 'links' => ['1' => (string) $second->id, '2' => (string) $first->id]])->assertSessionHasNoErrors()->assertSessionHas('success');
        $page = $this->said($this->get($this->url()));
        $this->assertStringNotContainsString('smetada təkrarlanır', $page, 'A person has looked at them.');
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame([['3', '300.0000'], ['2', '100.0000'], ['014', '14']], [
            array_values($first->refresh()->only(['seq', 'quantity'])), array_values($second->refresh()->only(['seq', 'quantity'])), [$zero->refresh()->seq, $plain->refresh()->seq],
        ]);

        // As many as before: then their order says which is which, whatever became of the numbers and the quantities.
        $this->renewed([$this->row('5', '60'), $this->row('6', '110'), $this->row('7', '310'), $this->row('14', '7', site: 'B02'), $this->row('014', '100', site: 'B02')]);
        $this->assertSame(['7', '6'], [$first->refresh()->seq, $second->refresh()->seq]);
    }

    public function test_a_pair_made_by_the_system_can_be_undone(): void
    {
        $line = $this->line('1', '10', more: ['spec' => 'TP-120']);
        $this->compared([$this->row('9', '10', ['spec' => 'TP-120'])]);
        $this->assertStringContainsString('B01-001 → B01-009', $this->listed('nomre'));
        $this->post($this->url(), ['action' => 'link', 'links' => ['0' => '0']])->assertSessionHas('success');
        $this->assertSame(['', true, true], [$this->listed('nomre'), str_contains($this->listed('yeni'), 'B01-009'), str_contains($this->listed('cixan'), 'B01-001')]);
        // It is chosen now, so nobody is asked about it again.
        $this->assertStringNotContainsString('əvvəlkilərdən biri ola bilər', $this->said($this->get($this->url())));
        $this->keep()->assertSessionHasNoErrors();
        $this->assertTrue($line->refresh()->isRemoved());
        $this->assertNotSame($line->id, $this->estimate->lines()->sole()->id);
    }

    public function test_another_name_or_mark_can_be_the_same_line_by_hand(): void
    {
        $line = $this->line('5', '100', more: ['name' => 'Metal kirəmit', 'spec' => 'RAL 8017']);
        $this->ask($line, '40');
        $page = $this->compared([$this->row('5', '100', ['name' => 'Metal-dam örtüyü', 'spec' => 'RAL 7016'])]);
        $this->assertStringContainsString('Yeni 1 Çıxarılan 1', $page);
        $this->assertStringContainsString('B01-005 Metal kirəmit, RAL 8017, 100 m²', $this->listed('yeni'));
        $this->post($this->url(), ['action' => 'link', 'links' => [$this->choice('Metal-dam örtüyü') => $line->id]])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Ad: Metal kirəmit → Metal-dam örtüyü Marka, xüsusiyyət: RAL 8017 → RAL 7016', $this->listed('deyisen'));
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame([$line->id, 'Metal-dam örtüyü', 'RAL 7016'], [$this->estimate->lines()->sole()->id, $line->refresh()->name, $line->spec]);
    }

    public function test_lines_change_numbers_with_each_other_and_take_those_that_are_free(): void
    {
        $names = ['Beton', 'Armatur', 'Qəlib', 'Məftil'];
        $lines = array_map(fn (string $name, int $n) => $this->line((string) $n, (string) ($n * 10), more: ['name' => $name]), $names, range(1, 4));
        // 1 ↔ 2, the third is gone and the fourth takes its number.
        $this->renewed([$this->row('1', '20', ['name' => 'Armatur']), $this->row('2', '10', ['name' => 'Beton']), $this->row('3', '40', ['name' => 'Məftil'])]);
        $this->assertSame([[$lines[1]->id, '1'], [$lines[0]->id, '2'], [$lines[3]->id, '3']], $this->estimate->lines()->get()->map(fn (EstimateLine $line) => [$line->id, $line->seq])->all());
        $this->assertSame([$lines[2]->id, '3'], [$this->estimate->removedLines()->sole()->id, $lines[2]->refresh()->seq]);
        // The third comes back in the next version under another number and is itself again.
        $this->renewed([$this->row('1', '20', ['name' => 'Armatur']), $this->row('2', '10', ['name' => 'Beton']), $this->row('3', '40', ['name' => 'Məftil']), $this->row('4', '30', ['name' => 'Qəlib'])]);
        $this->assertSame([3, ['B01-001' => '20', 'B01-002' => '10', 'B01-003' => '40', 'B01-004' => '30'], null], [$this->estimate->version, $this->present(), $lines[2]->refresh()->removed_in]);
        $this->assertSame([$lines[1]->id, $lines[0]->id, $lines[3]->id, $lines[2]->id], $this->estimate->lines()->pluck('id')->all());
    }

    public function test_after_a_wrong_file_the_right_one_brings_everything_back(): void
    {
        [$roof, $brick, $sand] = [$this->line('1', '100'), $this->line('2', '1000', more: ['name' => 'Kərpic', 'unit' => 'ədəd', 'sale_price' => '1', 'purchase_price' => '0.5', 'labor_price' => '0.1']), $this->line('3', '50', more: ['name' => 'Qum', 'unit' => 'm³'])];
        $this->receive($this->ordered($brick, '1000', '0.5'), '600');
        $this->move($brick, 'ver', '500')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$brick, '200'], [$roof, '50']], [[$brick, '200']]))->assertSessionHasNoErrors();
        $state = fn () => [$this->percent(), $this->present(), array_map(strval(...), array_values((array) Totals::of($this->project->refresh()))), array_map(strval(...), [$this->need($brick->refresh())->plan, $this->need($brick)->onHand, $this->need($brick)->toBuy()])];
        $right = $state();
        $rows = fn (string $sand) => [$this->row('1', '100'), $this->row('2', '1000', ['name' => 'Kərpic', 'unit' => 'ədəd', 'sale_price' => '1', 'purchase_price' => '0.5', 'labor_price' => '0.1']), $this->row('3', $sand, ['name' => 'Qum', 'unit' => 'm³'])];

        $this->renewed([$this->row('1', '100')]);
        $this->assertNotSame($right, $state());
        $page = $this->compared($rows('60'));
        $this->assertStringContainsString('Dəyişən 0 Yeni nömrə 0 Yeni 0 Qayıdan 2 Çıxarılan 0 Dəyişmir 1', $page);
        $this->assertStringContainsString('B01-002 Kərpic Dam işləri Versiya 2 ilə çıxarılmışdı. Var: sifariş, qəbul, istifadə, görülən iş', $this->listed('qayidan'));
        $this->assertStringContainsString('B01-003 Qum Dam işləri Miqdar: 50 → 60 m³ (+10) Versiya 2 ilə çıxarılmışdı', $this->listed('qayidan'));
        $this->assertStringNotContainsString('hansı mövqedir', $page);

        $this->renewed($rows('50'));
        $this->assertSame([[$roof->id, $brick->id, $sand->id], 0, 3], [$this->estimate->lines()->pluck('id')->all(), $this->estimate->removedLines()->count(), $this->estimate->version]);
        $this->assertSame($right, $state());
        $this->assertStringContainsString('yeni: 0, çıxarılan: 0, qayıdan: 2', LogEntry::where('text', 'like', '%versiya 3%')->sole()->text);
    }

    /** Two lines say the same and went at different times. The one whose number the file has comes back, although the other one went later. */
    public function test_of_two_equal_lines_the_one_with_the_number_of_the_file_comes_back(): void
    {
        $cement = ['name' => 'Sement', 'unit' => 'kisə'];
        [$roof, $first, $second] = [$this->line('1', '100'), $this->line('2', '50', more: $cement), $this->line('3', '50', more: $cement)];
        $this->bring($second, '40');
        $this->renewed([$this->row('1', '100'), $this->row('2', '50', $cement)]);
        $this->renewed([$this->row('1', '100')]);
        $this->renewed([$this->row('1', '100'), $this->row('3', '50', $cement)]);
        $this->assertSame([[$roof->id, $second->id], [$first->id]], [$this->estimate->lines()->pluck('id')->all(), $this->estimate->removedLines()->pluck('id')->all()]);
        // With a number that neither of them had, the last one that went is offered, as before.
        $this->renewed([$this->row('1', '100')]);
        $this->renewed([$this->row('1', '100'), $this->row('9', '50', $cement)]);
        $this->assertSame([$roof->id, $second->id], $this->estimate->lines()->pluck('id')->all());
    }

    public function test_a_line_that_seems_to_be_back_can_be_a_new_one_or_another_one(): void
    {
        [$pipe, $thick] = [$this->line('1', '10', more: ['name' => 'Boru']), $this->line('2', '20', more: ['name' => 'Boru 20 mm'])];
        $this->renewed([$this->row('2', '20', ['name' => 'Boru 20 mm'])]);
        $file = [$this->row('7', '30', ['name' => 'Boru'])];
        $this->assertStringContainsString('Qayıdan 1 Çıxarılan 1', $this->compared($file));
        $this->assertStringContainsString('B01-001 → B01-007 Boru Dam işləri Bu, əvvəlki hansı mövqedir? Yeni mövqedir B01-001 Boru, 10 m² B01-002 Boru 20 mm, 20 m²', $this->listed('qayidan'));
        // Pressing the button without touching the choice leaves it as it is.
        $this->post($this->url(), ['action' => 'link', 'links' => ['0' => (string) $pipe->id]])->assertSessionHasNoErrors()->assertSessionMissing('success');
        $this->post($this->url(), ['action' => 'link', 'links' => ['0' => (string) $thick->id]])->assertSessionHas('success');
        $this->assertStringContainsString('Yeni nömrə 1 Yeni 0 Çıxarılan 0', $this->said($this->get($this->url())));
        $this->post($this->url(), ['action' => 'link', 'links' => ['0' => '0']])->assertSessionHas('success');
        $this->assertStringContainsString('Yeni nömrə 0 Yeni 1 Çıxarılan 1', $this->said($this->get($this->url())));
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame([2, 3], [$pipe->refresh()->removed_in, $thick->refresh()->removed_in]);
        $this->assertNotContains($this->estimate->lines()->sole()->id, [$pipe->id, $thick->id]);
    }

    public function test_a_line_taken_out_by_a_wrong_file_can_be_chosen_by_hand(): void
    {
        [$roof, $gutter, $door] = [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Novça', 'unit' => 'm']), $this->line('3', '5', more: ['name' => 'Məhəccər', 'unit' => 'm'])];
        $this->bring($gutter, '40');
        $this->renewed([$this->row('1', '100')]);
        // The right file calls it by a better name. The rail has no papers, so nothing would be lost with it and it is not offered.
        $file = [$this->row('1', '100'), $this->row('2', '60', ['name' => 'Yağış novçası', 'unit' => 'm'])];
        $this->assertStringContainsString('1 yeni mövqe əvvəlkilərdən biri ola bilər', $this->compared($file));
        $this->assertStringContainsString('Yeni mövqedir B01-002 Novça, 50 m (versiya 2 ilə çıxarılıb) 60 m', $this->listed('yeni'));
        $links = fn (int $line) => ['action' => 'link', 'links' => [$this->choice('Yağış novçası') => (string) $line]];
        $this->post($this->url(), $links($gutter->id))->assertSessionHas('success');
        $this->assertStringContainsString('Ad: Novça → Yağış novçası Miqdar: 50 → 60 m (+10) Versiya 2 ilə çıxarılmışdı. Var: qəbul', $this->listed('qayidan'));
        // A mistake can be taken back, and that too.
        $this->post($this->url(), $links(0))->assertSessionHas('success');
        $this->assertStringContainsString('B01-002 Novça', $this->listed('yeni'));
        $this->post($this->url(), $links($gutter->id))->assertSessionHas('success');
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame([[$roof->id, $gutter->id], 2], [$this->estimate->refresh()->lines()->pluck('id')->all(), $door->refresh()->removed_in]);
        $this->assertNumbers(['40'], [$this->stock($gutter->refresh())->at('stock')]);

        // Once a later version stands without it, nobody is called to look at it again and again, but it can still be chosen.
        $this->renewed([$this->row('1', '100')]);
        $this->renewed([$this->row('1', '110')]);
        $this->assertStringNotContainsString('biri ola bilər', $this->compared([$this->row('1', '110'), $this->row('9', '5', ['name' => 'Kabel', 'unit' => 'm'])]));
        $this->assertStringContainsString('(versiya 4 ilə çıxarılıb)', $this->listed('yeni'));
    }

    public function test_a_choice_stays_when_a_colleague_takes_the_line_out(): void
    {
        [, $gutter] = [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Novça', 'unit' => 'm'])];
        $file = [$this->row('1', '100'), $this->row('2', '60', ['name' => 'Yağış novçası', 'unit' => 'm'])];
        $this->load($file)->assertSessionHasNoErrors();
        $this->post($this->url(), ['action' => 'link', 'links' => ['1' => (string) $gutter->id]])->assertSessionHas('success');
        $this->load([$this->row('1', '100')], who: 'director')->assertSessionHasNoErrors();
        $this->keep()->assertSessionHasNoErrors();
        $this->assertTrue($gutter->refresh()->isRemoved());
        $this->switchTo('estimator');
        $this->assertStringContainsString('Ad: Novça → Yağış novçası', $this->listed('qayidan'));
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame([null, 'Yağış novçası', 3], [$gutter->refresh()->removed_in, $gutter->name, $this->estimate->refresh()->version]);
    }

    public function test_a_removed_line_leaves_the_plan_and_its_papers_stay(): void
    {
        [$roof, $brick] = [$this->line('1', '100'), $this->line('2', '1000', more: ['name' => 'Kərpic', 'unit' => 'ədəd', 'sale_price' => '1', 'purchase_price' => '0.5', 'labor_price' => '0.1'])];
        $this->receive($this->ordered($brick, '1000', '0.5'), '600');
        $this->move($brick, 'ver', '500')->assertSessionHasNoErrors();
        $this->approve($this->reported([[$brick, '200'], [$roof, '50']], [[$brick, '200']]))->assertSessionHasNoErrors();
        // 200 × 1 + 50 × 22 of 1000 × 1 + 100 × 22
        $this->assertSame('40.6', $this->percent());
        $open = $this->report(more: ['work_date' => '2026-12-22']);
        $this->fill($open, [[$brick, '30']]);

        $this->renewed([$this->row('1', '100')]);
        // 50 × 22 of 100 × 22: the brick is neither in what is planned nor in what is done.
        $this->assertSame(['50.0', '2200.00', '1700.00'], [$this->percent(), (string) Totals::of($this->project)->sale, (string) Totals::of($this->project)->cost]);
        $need = $this->need($brick->refresh());
        $this->assertNumbers(['0', '200', '400', '400', '-1000'], [$need->plan, $need->used, $need->onHand, $need->onWay, $need->toBuy()]);

        // Nobody finds it where new work and new material are chosen.
        foreach (['foreman' => route('requests.create', $this->project->id), 'finance' => route('expenses.create', ['layihe' => $this->project->id])] as $who => $url) {
            $this->switchTo($who)->get($url)->assertOk()->assertDontSee('Kərpic');
        }
        $this->switchTo('director')->get(route('search', ['q' => 'kərpic']))->assertOk()->assertDontSee(route('estimates.show', [$this->estimate->id, 'q' => 'B01-002']));
        $this->get(route('panel.show', [$this->project->id, 'icra']))->assertOk()->assertSee('Dam örtüyü')->assertDontSee('Kərpic');
        // What has been done with it is seen everywhere, and the store says why it is not in the estimate.
        $this->switchTo('storekeeper')->get(route('stock', $this->project->id))->assertOk()->assertSee('Kərpic');
        $this->get(route('stock.item', [$this->project->id, $brick->id]))->assertOk()->assertSee('smetadan çıxarılıb');
        $this->get(route('search', ['q' => 'kərpic qalıq']))->assertRedirect(route('stock.item', [$this->project->id, $brick->id]));
        $this->move($brick, 'qaytar', '100')->assertSessionHasNoErrors();

        // The invoice for it is still to come, and the rest of it on the site can be used up.
        $invoice = $this->invoice([[$brick, '600', '0.5']], post: false);
        $this->get(route('invoices.line', [$invoice->id, $this->project->id]))->assertOk()->assertSee('Kərpic');
        $this->switchTo('foreman')->get(route('reports.material', $open->id))->assertOk()->assertSee('Kərpic')->assertSee('Sahədə: 200 ədəd');
        $this->get(route('reports.work', $open->id))->assertOk()->assertSee('Kərpic');
        $this->fill($open, [], [[$brick, '150']]);
        $this->post(route('reports.send', $open->id))->assertSessionHasNoErrors();
        $this->approve($open)->assertSessionHasNoErrors();
        // Nothing of it is planned any more, so all of it is over the estimate.
        $this->assertSame([['0.0000', '30.0000'], '50.0'], [array_values($open->works()->sole()->only(['quantity', 'extra_quantity'])), $this->percent()]);
        $other = $this->report(more: ['work_date' => '2026-12-21']);
        $this->switchTo('foreman')->get(route('reports.work', $other->id))->assertOk()->assertDontSee('Kərpic');
        // The form was open before the brick left the estimate. The work is done, and what was typed is not lost.
        $this->post(route('reports.work', $other->id), ['movqe' => $brick->ref(), 'quantity' => '12,5'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame('12.5000', $other->works()->sole()->quantity);
    }

    public function test_a_removed_line_is_asked_for_only_with_a_reason(): void
    {
        [$roof, $brick] = [$this->line('1', '100'), $this->line('2', '1000', more: ['name' => 'Kərpic', 'unit' => 'ədəd'])];
        $waiting = $this->ask($brick, '100', send: false);
        $this->renewed([$this->row('1', '100')]);
        $this->switchTo('foreman')->post(route('requests.send', $waiting->request_id))->assertSessionHasErrors();
        $this->get(route('requests.show', $waiting->request_id))->assertOk()->assertSee('Kərpic')->assertSee('smetadan çıxarılıb');
        $this->post(route('requests.create', $this->project->id), $this->requestForm($brick, '5'))->assertSessionHasErrors('excess_reason');
    }

    /** What lies in the store for a building or a request is still there, and somebody waits for it. */
    public function test_what_is_kept_of_a_removed_line_stays_kept(): void
    {
        $cement = $this->line('7', '500', 'UM', $about = ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material', 'labor_price' => null]);
        [$one, $two] = [$this->line('1', '100')->site_id, $this->line('1', '100', 'B02')->site_id];
        $this->bring($cement, '100', '8');
        $asked = $this->ask($cement, '30', ['for_site_id' => $two]);
        $this->decide($asked, '30')->assertSessionHasNoErrors();
        $reserve = route('stock.reserve', [$this->project->id, $cement->ref()]);
        $aside = fn (string $quantity) => $this->switchTo('manager')->post($reserve, ['kept' => ['company' => [$one => $quantity]], 'version' => $this->versionOf($reserve), 'reason' => 'Yeni plan', 'form_key' => $this->key()])->assertSessionHas('success', 'Rezerv saxlanıldı.');
        $aside('40');

        $left = [$this->row('1', '100'), $this->row('1', '100', site: 'B02')];
        $this->renewed($left);
        $this->assertTrue($cement->refresh()->isRemoved());
        $material = route('stock.item', [$this->project->id, $cement->ref()]);
        $says = fn (string $page) => $this->said($this->switchTo('storekeeper')->get($page)->assertOk());
        $this->assertStringContainsString('smetadan çıxarılıb', $says($material));
        $this->assertStringContainsString('Anbarda 100 kisə Binalara ayrılıb 70 kisə Sərbəst 30 kisə', $says($material));
        $this->assertStringContainsString('Sahəyə verilməlidir', $says(route('stock', $this->project->id)));
        // What is kept is changed, given and freed as before.
        $aside('10');
        $this->move($cement, 'ver', '71', ['for_site_id' => $one])->assertSessionHasErrors(['quantity' => 'Bina B01 üçün ən çox 70 kisə vermək olar. Sərbəst: 60. Ayrılıb: Bina B01 üçün 10, Bina B02 üçün 30.']);
        $this->move($cement, 'ver', '20', ['for_site_id' => $two])->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->post(route('stock.release', $asked->id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('Anbarda 80 kisə Binalara ayrılıb 10 kisə Sərbəst 70 kisə', $says($material));

        // The right file brings the line back, and with it everything that is kept.
        $this->renewed([...$left, $this->row('7', '500', ['kind' => 'Material'] + $about, 'UM')]);
        $this->assertFalse($cement->refresh()->isRemoved());
        $this->assertStringContainsString('Anbarda 80 kisə Binalara ayrılıb 10 kisə Sərbəst 70 kisə', $says($material));
    }

    /** Asked for 500 m² of the roof, and then the estimate fell to 300. */
    public function test_what_is_not_needed_any_more_is_bought_only_with_a_reason(): void
    {
        $board = ['name' => 'Taxta', 'unit' => 'm³'];
        [$roof, $wood] = [$this->line('1', '500'), $this->line('2', '100', more: $board)];
        [$asked, $explained] = [$this->decided($roof, '500'), $this->decided($wood, '120', ['excess_reason' => 'Tullantı üçün'])];
        $this->renewed([$this->row('1', '300'), $this->row('2', '90', $board)]);
        $form = route('orders.create', $this->project->id);
        $this->switchTo('buyer')->get($form)->assertOk()->assertSee('data-l="Almaq lazımdır">300 m²', false)->assertSee('value="300"', false)->assertSee('Sifariş üzrə 500 m² qalıb, amma indi cəmi 300 m² lazımdır.')
            // Whoever has asked for more than the estimate said why, and nobody asks again.
            ->assertSee('data-l="Almaq lazımdır">120 m³', false)->assertDontSee('Sifariş üzrə 120');
        $reason = "lines.{$asked->id}.excess_reason";
        $this->from($form)->followingRedirects()->post(route('orders.store', $this->project->id), $this->orderForm([[$asked, '500', '12'], [$explained, '120', '3']]))
            ->assertOk()->assertSee('Almaq lazımdır: 300 m². Artıq alırsınızsa, səbəbini yazın.')->assertSee('value="500"', false);
        $this->assertSame(0, PurchaseOrder::count());
        $this->buy([[$asked, '300', '12'], [$explained, '120', '3']]);

        // The rest of the request is still open, and nobody needs it.
        $this->get($form)->assertOk()->assertSee('data-l="Almaq lazımdır">0 m²', false)->assertSee('Sifariş üzrə 200 m² qalıb, amma bu daha lazım deyil.');
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$asked, '1', '12']]))->assertSessionHasErrors([$reason => 'Almaq lazımdır: 0 m². Artıq alırsınızsa, səbəbini yazın.']);
        $more = $this->buy([[$asked, '10', '12']], ['lines' => [$asked->id => ['excess_reason' => 'Bütöv rulon']]]);
        $this->assertSame('Bütöv rulon', $more->lines()->sole()->excess_reason);
    }

    /** The reason still says why it is more than this estimate has. */
    public function test_a_new_version_of_another_estimate_asks_for_no_reason_again(): void
    {
        $roof = $this->line('1', '500');
        $other = Estimate::create([...$this->estimate->only(['project_id', 'vat', 'file', 'user_id']), 'number' => 'S-2']);
        $first = $this->decided($roof, '500');
        $this->ordered($roof, '50', more: ['excess_reason' => 'Tullantı üçün']);
        $this->travel(1)->minutes();
        $this->renewed([$this->row('1', '1200', ['name' => 'Kərpic'], 'B02')], estimate: $other);
        $needed = fn (string $quantity) => $this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk()->assertSee("data-l=\"Almaq lazımdır\">{$quantity} m²", false);
        $needed('500');
        $this->renewed([$this->row('1', '490')]);
        $needed('440');
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$first, '500', '12']]))->assertSessionHasErrors("lines.{$first->id}.excess_reason");
    }

    public function test_a_draft_order_from_before_the_smaller_estimate_is_not_placed_as_it_is(): void
    {
        $asked = $this->decided($this->line('1', '500'), '500');
        $draft = $this->buy([[$asked, '500', '12']], ['action' => 'draft']);
        $this->renewed([$this->row('1', '300')]);
        $form = route('orders.show', $draft->id);
        $this->switchTo('buyer')->get($form)->assertOk()->assertSee('data-l="Almaq lazımdır">300 m²', false)->assertSee('value="500"', false);
        $place = fn (string $quantity) => $this->put(route('orders.update', $draft->id), $this->orderForm([[$asked, $quantity, '12']], ['version' => $this->versionOf($form)]));
        $place('500')->assertSessionHasErrors("lines.{$asked->id}.excess_reason");
        $this->assertSame('draft', $draft->fresh()->status);
        $place('300')->assertSessionHasNoErrors();
        $this->assertSame('ordered', $draft->fresh()->status);
    }

    public function test_two_requests_for_one_material_do_not_make_it_needed_twice(): void
    {
        $roof = $this->line('1', '500');
        $first = $this->decided($roof, '300');
        $order = $this->buy([[$first, '300', '12']]);
        $second = $this->decided($roof, '200');
        $this->switchTo('buyer')->post(route('orders.cancel', $order->id), ['reason' => 'Təchizatçı gecikir'])->assertSessionHasNoErrors();
        $this->renewed([$this->row('1', '350')]);
        $this->switchTo('buyer')->get(route('orders.create', $this->project->id))->assertOk()->assertSeeInOrder(['data-l="Almaq lazımdır">300 m²', 'data-l="Almaq lazımdır">50 m²'], false);
        $this->post(route('orders.store', $this->project->id), $this->orderForm([[$first, '300', '12'], [$second, '51', '12']]))->assertSessionHasErrors("lines.{$second->id}.excess_reason")->assertSessionDoesntHaveErrors("lines.{$first->id}.excess_reason");
        // Less for the first one leaves more for the second.
        $this->assertSame(2, $this->buy([[$first, '150', '12'], [$second, '200', '12']])->lines()->count());
    }

    public function test_the_comparison_says_what_there_is_already_of_what_gets_another_quantity(): void
    {
        $this->receive($this->ordered($this->line('1', '500'), '500'), '100');
        $this->ordered($this->line('2', '200', more: ['name' => 'Suvaq']), '200');
        $this->line('3', '80', more: ['name' => 'Boya']);
        $this->load([$this->row('1', '300'), $this->row('2', '200', ['name' => 'Suvaq', 'section' => 'Divarlar']), $this->row('3', '70', ['name' => 'Boya'])])->assertSessionHasNoErrors();
        $list = $this->listed('deyisen');
        $this->assertStringContainsString('Miqdar: 500 → 300 m² (-200) Var: sifariş, qəbul', $list);
        // Another section takes nothing away from what was ordered, and of the paint there is nothing yet.
        $this->assertSame(1, substr_count($list, 'Var: '), $list);
    }

    public function test_the_contract_price_stays_and_the_difference_is_shown(): void
    {
        $tender = $this->tender();
        $this->offer($tender, '22');
        $contract = $this->contract($tender);
        $estimate = $tender->estimates()->sole();
        $line = $estimate->lines()->sole();
        $this->project = $tender->refresh();
        $this->project->members()->syncWithoutDetaching(array_column($this->people, 'id'));
        $rows = fn (?string $gutter) => [$this->row('1', '120', ['sale_price' => '30', 'purchase_price' => null, 'labor_price' => '6']), $this->row('2', '10', ['name' => 'Novça', 'unit' => 'm', 'sale_price' => $gutter])];
        $page = $this->compared($rows(null), $estimate);
        $this->assertStringContainsString('Faylda satış qiyməti 30,00. Müqavilə qiyməti qalır: 22,00.', $this->listed('deyisen', $estimate));
        $this->assertStringContainsString('Müqavilənin məbləği, indi 2 200,00 AZN Dəyişiklik təsdiqlənsə məlum deyil Fərq natamam 1 mövqenin satış qiyməti yazılmayıb.', $page);
        $this->assertStringNotContainsString('Versiya 3 kimi saxla', $page);
        $this->keep(estimate: $estimate)->assertSessionHasErrors('project');
        $this->assertSame(['100', 2], [qty($line->refresh()->quantity), $estimate->refresh()->version]);

        // The volume and the gutter are agreed on, at 22 and 8. The labour concerns the company alone and comes with the next version.
        $this->changeApproved($this->changeFromFile($rows('8'), $estimate));
        $this->assertSame(['120.0000', '22.0000', '12.0000', '5.0000'], array_values($line->refresh()->only(['quantity', 'sale_price', 'purchase_price', 'labor_price'])));
        $this->assertStringContainsString('müqavilənin məbləği (2 720,00 AZN) dəyişmir', $this->compared($rows('8'), $estimate));
        $this->keep(estimate: $estimate)->assertSessionHasNoErrors();
        // The empty purchase price has changed nothing.
        $this->assertSame(['120.0000', '22.0000', '12.0000', '6.0000'], array_values($line->refresh()->only(['quantity', 'sale_price', 'purchase_price', 'labor_price'])));
        $this->assertSame(['2720.00', '2200.00', '2720.00', 4], [(string) Totals::of($tender)->sale, (string) $contract->refresh()->amount, (string) $contract->sum(), $estimate->refresh()->version]);
        // A file whose only news is a price that the contract does not let in changes nothing.
        $page = $this->compared([$this->row('1', '120', ['sale_price' => '31', 'labor_price' => '6']), $this->row('2', '10', ['name' => 'Novça', 'unit' => 'm', 'sale_price' => '8'])], $estimate);
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $page);
        $this->assertStringContainsString('Faylda satış qiyməti 31,00', $page);
        $this->keep(estimate: $estimate)->assertSessionHasErrors('project');
        $this->assertSame(4, $estimate->refresh()->version);
    }

    public function test_a_line_that_the_contract_does_not_have_comes_back_with_the_price_of_the_file(): void
    {
        $gutter = ['name' => 'Novça', 'unit' => 'm', 'purchase_price' => '10', 'labor_price' => '2'];
        $tender = $this->tender();
        $estimate = $tender->estimates()->sole();
        // One was in the tender without a price and one with it; both were taken out before the offer.
        [$plain, $priced] = [$this->line('2', '50', more: ['sale_price' => null, ...$gutter], project: $tender), $this->line('3', '5', more: ['name' => 'Qapı', 'unit' => 'dəst', 'sale_price' => '7'], project: $tender)];
        $this->renewed([$this->row('1', '100', ['sale_price' => null])], estimate: $estimate);
        $this->offer($tender, '22');
        $this->contract($tender);
        $this->assertSame(3, $estimate->refresh()->agreed_version);
        $this->project = $tender->refresh();
        $this->project->members()->syncWithoutDetaching(array_column($this->people, 'id'));
        $rows = fn (?string $first, ?string $second) => [$this->row('1', '100'), $this->row('2', '50', ['sale_price' => $first, ...$gutter]), $this->row('3', '5', ['name' => 'Qapı', 'unit' => 'dəst', 'sale_price' => $second])];

        // The price that stands with them now is not one that anybody has agreed to.
        $this->assertStringContainsString('2 mövqenin satış qiyməti yazılmayıb.', $this->compared($rows(null, null), $estimate));
        $this->compared($rows('30', '450'), $estimate);
        $list = $this->listed('qayidan', $estimate);
        foreach (['Satış: yazılmayıb → 30,00', 'Satış: 7,00 → 450,00'] as $text) {
            $this->assertStringContainsString($text, $list);
        }
        $this->assertStringNotContainsString('Müqavilə qiyməti qalır', $list);
        $this->changeApproved($this->changeFromFile($rows('30', '450'), $estimate));
        $this->assertSame([$plain->id, '30.0000', $priced->id, '450.0000'], $estimate->lines()->where('seq', '!=', '1')->get()->flatMap(fn (EstimateLine $line) => [$line->id, $line->sale_price])->all());
        // The project goes on with it: 10 of 50 m at 30, of 100 × 22 + 50 × 30 + 5 × 450.
        $this->approve($this->reported([[$plain->refresh(), '10']]))->assertSessionHasNoErrors();
        $this->assertSame('5.0', $this->percent());

        // From now on these prices are agreed on too: another file does not change them, and neither does a change in which the lines are missing. Of the gutter 10 m are done and stay.
        $this->changeApproved($this->changeFromFile([$this->row('1', '100')], $estimate));
        $this->assertSame(['10.0000', true], [$plain->refresh()->quantity, $priced->refresh()->isRemoved()]);
        $this->changeApproved($this->changeFromFile($rows('35', null), $estimate));
        $this->assertSame(['50.0000', '30.0000', '5.0000', '450.0000', false], [...array_values($plain->refresh()->only(['quantity', 'sale_price'])), ...array_values($priced->refresh()->only(['quantity', 'sale_price'])), $priced->isRemoved()]);
    }

    public function test_what_was_taken_out_before_a_contract_without_a_tender_was_never_agreed_on(): void
    {
        [$roof, $gutter] = [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Novça', 'unit' => 'm', 'sale_price' => '7'])];
        $this->renewed([$this->row('1', '100')]);
        // 100 × 22: the gutter is not in it.
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['amount' => '2200']))->assertSessionHasNoErrors();
        $change = $this->changeFromFile([$this->row('1', '100', ['sale_price' => '25']), $this->row('2', '50', ['name' => 'Novça', 'unit' => 'm', 'sale_price' => '30'])]);
        $this->assertSame([$gutter->id], $change->lines()->pluck('estimate_line_id')->all());
        $this->changeApproved($change);
        $this->assertSame(['22.0000', '30.0000', '3700.00'], [$roof->refresh()->sale_price, $gutter->refresh()->sale_price, (string) $this->project->refresh()->contract->sum()]);
    }

    public function test_a_price_that_the_contract_refuses_is_no_change(): void
    {
        [$this->line('1', '100'), $this->line('2', '50', more: ['name' => 'Novça', 'unit' => 'm'])];
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['amount' => '3300']))->assertSessionHasNoErrors();
        $rows = fn (string $quantity, string $labor) => [$this->row('1', '100', ['sale_price' => '25']), $this->row('2', $quantity, ['name' => 'Novça', 'unit' => 'm', 'labor_price' => $labor])];
        $page = $this->compared($rows('50', '6'));
        $this->assertStringContainsString('Dəyişən 1 Qiyməti qalır 1 Yeni nömrə 0 Yeni 0 Çıxarılan 0 Dəyişmir 0', $page);
        $this->assertStringContainsString('B01-001 Dam örtüyü Dam işləri Faylda satış qiyməti 25,00. Müqavilə qiyməti qalır: 22,00.', $this->listed('qiymet'));
        $this->keep()->assertSessionHas('success', 'Versiya 2 saxlanıldı. Dəyişən: 1, nömrəsi dəyişən: 0, yeni: 0, çıxarılan: 0.');
        // It does not ask for a change of the contract either: the request is about the gutter alone.
        $change = $this->changeFromFile($rows('51', '6'));
        $this->assertSame(['volume', '1.0000', '22.0000'], array_values($change->lines()->sole()->only(['what', 'quantity', 'sale_price'])));
    }

    public function test_sums_that_are_not_known_are_not_shown_as_zero(): void
    {
        $this->line('1', '100', more: ['purchase_price' => null]);
        $page = $this->compared([$this->row('1', '100'), $this->row('2', '5', ['name' => 'Qapı', 'labor_price' => null])]);
        foreach (['Plan maya dəyəri, AZN: məlum deyil → 1 700,00.', 'Hazırkı smetada 1 mövqenin alış və ya işçilik qiyməti məlum deyil', 'Yeni versiyada 1 mövqenin alış və ya işçilik qiyməti məlum deyil'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        // In a tender the sale prices come last.
        $tender = $this->tender();
        $estimate = $tender->estimates()->sole();
        $page = $this->compared([$this->row('1', '100', ['sale_price' => null]), $this->row('2', '40', ['name' => 'Novça', 'sale_price' => null])], $estimate);
        foreach (['Satış dəyəri, indi məlum deyil Yeni versiyada məlum deyil Fərq məlum deyil', 'Yeni versiyada 2 mövqenin satış qiyməti hələ yoxdur'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringContainsString('Yeni versiyada 220,00 AZN', $this->compared([$this->row('1', '10', ['sale_price' => '22']), $this->row('2', '40', ['name' => 'Novça', 'sale_price' => null])], $estimate));
    }

    public function test_without_a_contract_the_sale_price_changes_too(): void
    {
        $line = $this->line('1', '100');
        $this->compared([$this->row('1', '100', ['sale_price' => '24.5', 'purchase_price' => '13', 'labor_price' => null])]);
        $this->assertStringContainsString('Satış: 22,00 → 24,50 Alış: 12,00 → 13,00', $this->listed('deyisen'));
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame(['24.5000', '13.0000', '5.0000'], array_values($line->refresh()->only(['sale_price', 'purchase_price', 'labor_price'])));
        // Who changed the purchase price and when is written down as after a change by hand.
        $change = PriceChange::sole();
        $this->assertSame([$line->id, 'purchase_price', '12.0000', '13.0000', $this->people['estimator']->id], [$change->estimate_line_id, $change->field, $change->old_price, $change->new_price, $change->user_id]);
        $this->renewed([$this->row('2', '5', ['name' => 'Novça', 'unit' => 'm'])]);
        $this->get(route('estimates.prices', $this->estimate->id))->assertOk()->assertSee('Alış: 12,00 → 13,00');
        $this->assertSame([], LogEntry::where('text', 'like', '%Smeta S-1%')->get()->filter(fn (LogEntry $entry) => preg_match('/12|13|24|22/', $entry->text) === 1)->values()->all(), 'The journal names no prices.');
    }

    public function test_a_tender_takes_a_new_version_until_the_customer_has_answered(): void
    {
        $tender = $this->tender();
        $estimate = $tender->estimates()->sole();
        $offer = $this->draftOffer($tender, '22');
        $page = $this->compared([$this->row('1', '150', ['sale_price' => null]), $this->row('2', '10', ['name' => 'Novça', 'unit' => 'm', 'sale_price' => null])], $estimate);
        $this->assertStringContainsString('Qiymət təklifində yazılmış satış qiymətləri olduğu kimi qalır.', $page);
        $this->keep(estimate: $estimate)->assertSessionHasNoErrors();
        // The version in work follows the estimate: the price is kept and the new line waits for one.
        $this->assertSame(['22', ''], array_values($this->priceForm($offer)['rows']));
        $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasErrors();
        $form = $this->priceForm($offer);
        $this->post(route('offers.save', $offer->id), [...$form, 'action' => 'send', 'rows' => array_map(fn (string $price) => $price ?: '9', $form['rows'])])->assertSessionHasNoErrors();
        $this->approveOffer($offer)->assertSessionHasNoErrors();
        // 150 × 22 + 10 × 9
        $this->assertSame('3390.00', $offer->refresh()->amount);

        // An approved version is a promise with its own numbers.
        $this->assertStringContainsString('Təsdiqlənmiş versiya yeni smetaya uyğun olmayacaq', $this->compared([$this->row('1', '160', ['sale_price' => null])], $estimate));
        $this->keep(estimate: $estimate)->assertSessionHasNoErrors();
        $this->assertSame(['3390.00', 2, ['B01-001' => '160']], [$offer->refresh()->amount, DB::table('offer_lines')->where('offer_id', $offer->id)->count(), $this->present($estimate)]);

        $this->load([$this->row('1', '170', ['sale_price' => null])], $estimate)->assertSessionHasNoErrors();
        $mark = $this->versionOf($this->url($estimate));
        $this->switchTo('manager')->post(route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'decided_on' => '2026-12-23', 'reason' => 'Baha'])->assertSessionHasNoErrors();
        $this->switchTo('estimator');
        foreach ([$this->get(route('estimates.renew', $estimate->id)), $this->get($this->url($estimate)), $this->post($this->url($estimate), ['action' => 'save', 'version' => $mark]), $this->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook([$this->row('1')])])] as $answer) {
            $answer->assertRedirect(route('tenders.show', $tender->id));
        }
        $this->get(route('estimates.show', $estimate->id))->assertOk()->assertDontSee('Yeni versiya');
        $this->assertSame(['B01-001' => '160'], $this->present($estimate));
    }

    public function test_an_estimate_of_a_tender_goes_away_with_all_its_versions(): void
    {
        $tender = $this->tender();
        $estimate = $tender->estimates()->sole();
        $this->renewed([$this->row('2', '10', ['name' => 'Novça', 'unit' => 'm'])], estimate: $estimate);
        $this->renewed([$this->row('3', '10', ['name' => 'Qapı', 'unit' => 'dəst'])], estimate: $estimate);
        $files = Storage::allFiles('estimates');
        $this->assertCount(2, $files);
        // A colleague is comparing one more file at that moment.
        $this->load([$this->row('1', '7')], $estimate, 'director')->assertSessionHasNoErrors();
        $this->assertCount(1, Storage::allFiles('drafts'));
        $this->switchTo('estimator')->delete(route('estimates.drop', $estimate->id))->assertSessionHas('success', 'Smeta silindi.');
        $this->assertSame([[], [], 0, 0, 0, 0], [Storage::allFiles('estimates'), Storage::allFiles('drafts'), ImportDraft::count(), EstimateLine::where('estimate_id', $estimate->id)->count(), DB::table('estimate_versions')->count(), DB::table('estimate_version_lines')->count()]);
    }

    public function test_only_those_who_load_estimates_renew_them(): void
    {
        $this->line('1', '100');
        $this->people['estimator']->forceFill(['can_view_costs' => false])->save();
        $urls = [route('estimates.renew', $this->estimate->id), $this->url(), route('estimates.excel', $this->estimate->id)];
        foreach (['manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'pricer', 'finance', 'admin', 'customer'] as $who) {
            $this->switchTo($who);
            foreach ($urls as $url) {
                $this->get($url)->assertForbidden();
            }
            $this->post($urls[0], ['file' => $this->workbook([$this->row('1', '7')])])->assertForbidden();
            $this->post($urls[1], ['action' => 'save'])->assertForbidden();
        }
        $this->switchTo('manager')->get(route('estimates.show', $this->estimate->id))->assertOk()->assertDontSee('Yeni versiya');
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('estimator')->get(route('estimates.show', $this->estimate->id))->assertOk()->assertSee($urls[0]);

        // Another project is not there at all, and neither is a file that a colleague is still looking at.
        $this->load([$this->row('1', '7')], who: 'director')->assertSessionHasNoErrors();
        $this->switchTo('estimator')->get($this->url())->assertRedirect($urls[0]);
        $this->post($this->url(), ['action' => 'save'])->assertRedirect(route('estimates.show', $this->estimate->id))->assertSessionHas('warning');
        $this->project->members()->detach($this->people['estimator']);
        $this->switchTo('estimator');
        foreach ($urls as $url) {
            $this->get($url)->assertNotFound();
        }
        $this->post($urls[0], ['file' => $this->workbook([$this->row('1', '7')])])->assertNotFound();
        $this->post($urls[1], ['action' => 'save'])->assertNotFound();
        $this->assertSame([1, ['B01-001' => '100']], [ImportDraft::count(), $this->present()]);
    }

    public function test_a_closed_project_keeps_its_estimate(): void
    {
        $this->line('1', '100');
        $this->load([$this->row('1', '7')])->assertSessionHasNoErrors();
        $mark = $this->versionOf($this->url());
        // The project is closed while the button is being pressed.
        $this->meanwhile(fn () => Project::whereKey($this->project->id)->update(['status' => 'closed']));
        $this->post($this->url(), ['action' => 'save', 'version' => $mark])->assertSessionHasErrors('project');
        $this->project->update(['status' => 'closed']);
        foreach (['get', 'post'] as $method) {
            $this->{$method}(route('estimates.renew', $this->estimate->id))->assertRedirect(route('projects.show', $this->project->id));
            $this->{$method}($this->url())->assertRedirect(route('projects.show', $this->project->id));
        }
        $this->get(route('estimates.show', $this->estimate->id))->assertOk()->assertDontSee('Yeni versiya');
        $this->assertSame([1, ['B01-001' => '100']], [$this->estimate->refresh()->version, $this->present()]);
    }

    public function test_what_has_changed_meanwhile_is_looked_at_again(): void
    {
        $line = $this->line('1', '100');
        $this->load([$this->row('1', '120')])->assertSessionHasNoErrors();
        $mark = $this->versionOf($this->url());
        // A colleague writes another purchase price before this press gets its turn, or before it is made at all.
        $this->meanwhile(fn () => EstimateLine::whereKey($line->id)->update(['purchase_price' => '14']));
        $this->post($this->url(), ['action' => 'save', 'version' => $mark])->assertSessionHasErrors('project');
        $line->forceFill(['purchase_price' => '14'])->save();
        $this->followingRedirects()->from($this->url())->post($this->url(), ['action' => 'save', 'version' => $mark, 'note' => 'Sahə dəqiqləşdi'])
            ->assertSee('Siz baxarkən smeta və ya fayl dəyişib')->assertSee('Alış: 14,00 → <b>12,00</b>', false)->assertSee('value="Sahə dəqiqləşdi"', false);
        $this->assertSame(['100.0000', '14.0000'], array_values($line->refresh()->only(['quantity', 'purchase_price'])));

        // The second press finds the work done.
        $mark = $this->versionOf($this->url());
        $form = ['action' => 'save', 'version' => $mark];
        $this->post($this->url(), $form)->assertSessionHas('success');
        $this->post($this->url(), $form)->assertRedirect(route('estimates.show', $this->estimate->id))->assertSessionHas('warning', 'Bu fayl artıq saxlanılıb, təkrar yazılmadı.');
        $this->assertSame([2, 1], [$this->estimate->refresh()->version, $this->estimate->versions()->count()]);
    }

    public function test_a_file_that_does_not_fit_is_not_saved(): void
    {
        $line = $this->line('1', '100');
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $page = $this->compared([$this->row('1', '100')]));
        $this->assertStringNotContainsString('kimi saxla', $page);
        $this->keep()->assertSessionHasErrors(['project' => 'Bu fayl smetada heç nəyi dəyişmir.']);

        // The prices of the file include the tax and those here do not.
        $this->estimate->update(['vat' => 'ƏDV ilə']);
        $this->assertStringContainsString('Bu smetanın qiymətləri “ƏDV ilə”, faylda isə “ƏDV-siz” yazılıb', $this->compared([$this->row('1', '120')]));
        $this->keep()->assertSessionHasErrors('project');
        $this->estimate->update(['vat' => 'ƏDV-siz']);

        // Mistakes in the rows are listed as after the first loading.
        $this->load([$this->row('1', 'yüz'), $this->row('', '5')])->assertRedirect($this->url());
        $this->get($this->url())->assertOk()->assertSee('2 səhv tapıldı')->assertSee('Miqdar rəqəm deyil: “yüz”')->assertDontSee('kimi saxla');
        $this->post($this->url(), ['action' => 'save'])->assertRedirect($this->url());
        $this->load($this->upload('smeta.xlsx', 'not a workbook'))->assertSessionHasErrors('file');
        $this->load($this->upload('smeta.pdf', '%PDF-1.4'))->assertSessionHasErrors(['file' => 'Yalnız .xlsx faylı qəbul edilir. Foto, skan və PDF yüklənmir.']);
        $this->post(route('estimates.renew', $this->estimate->id))->assertSessionHasErrors('file');

        // Another estimate altogether.
        $this->load($this->workbook([$this->row('7', '1', ['name' => 'Lift', 'unit' => 'ədəd'])], 'S-9'));
        $this->get($this->url())->assertOk()->assertSee('Faylda smetanın nömrəsi “S-9” yazılıb, siz isə S-1 smetasını yeniləyirsiniz')->assertSee('heç bir mövqeyi bu faylda tapılmadı');
        $this->assertSame([1, ['B01-001' => '100']], [$this->estimate->refresh()->version, $this->present()]);
    }

    public function test_what_has_been_stored_does_not_become_work(): void
    {
        $line = $this->line('1', '100');
        $this->bring($line, '10');
        $this->assertStringContainsString('B01-001 Dam örtüyü: bu mövqe üzrə material əməliyyatları var (qəbul). Onun növü “İş” ola bilməz.', $this->compared([$this->row('1', '100', ['kind' => 'İş'])]));
        $this->keep()->assertSessionHasErrors('project');
        $this->assertSame('both', $line->refresh()->kind);
        // Without material behind it a line may become work, and a request that was cancelled is nothing behind it.
        $other = $this->line('2', '5', more: ['name' => 'Təmizlik']);
        $asked = $this->ask($other, '5');
        $this->post(route('requests.cancel', $asked->request_id), ['reason' => 'Bu yalnız işdir'])->assertSessionHasNoErrors();
        $this->renewed([$this->row('1', '100'), $this->row('2', '5', ['name' => 'Təmizlik', 'kind' => 'İş'])]);
        $this->assertSame('work', $other->refresh()->kind);
    }

    /** Whatever has lain in the store has its page there for ever, even if it went back to where it had come from. A transfer that nobody has allowed has moved nothing. */
    public function test_what_another_building_has_given_does_not_become_work(): void
    {
        [$from, $to] = [$this->line('1', '100'), $this->line('1', '100', 'B02')];
        $transfer = DB::table('transfers')->insertGetId([
            'project_id' => $this->project->id, 'number' => 1, 'site_id' => $from->site_id, 'estimate_line_id' => $from->id, 'to_site_id' => $to->site_id, 'to_line_id' => $to->id,
            'owner' => 'company', 'quantity' => '5', 'happened_on' => today(), 'reason' => 'Orada lazımdır', 'status' => 'waiting', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key(),
        ]);
        foreach (['refused' => [], 'withdrawn' => [], 'waiting' => ['material köçürməsi'], 'confirmed' => ['material köçürməsi'], 'cancelled' => ['material köçürməsi']] as $status => $done) {
            DB::table('transfers')->where('id', $transfer)->update(['status' => $status]);
            $found = Estimates::operations([$from->id, $to->id]);
            $this->assertSame([$done, $done], [$found[$from->id] ?? [], $found[$to->id] ?? []], $status);
        }
        foreach ([[null, 'stock'], ['stock', null]] as [$out, $in]) {
            (new StockMovement(['project_id' => $this->project->id, 'owner' => 'company', 'kind' => 'transfer', 'from_place' => $out, 'to_place' => $in, 'quantity' => '5', 'transfer_id' => $transfer, 'user_id' => $this->people['manager']->id, 'happened_on' => today()]))->setItem($to)->save();
        }
        $page = $this->compared([$this->row('1', '100'), $this->row('1', '100', ['kind' => 'İş'], 'B02')]);
        $this->assertStringContainsString('B02-001 Dam örtüyü: bu mövqe üzrə material əməliyyatları var (material köçürməsi). Onun növü “İş” ola bilməz.', $page);
        $this->keep()->assertSessionHasErrors('project');
        $this->switchTo('storekeeper')->get(route('stock', $this->project->id))->assertOk()->assertSee($page = route('stock.item', [$this->project->id, $to->ref()]));
        $this->get($page)->assertOk()->assertSee('Binalar arası köçürmə');
    }

    public function test_the_first_loading_and_the_renewal_do_not_get_in_each_others_way(): void
    {
        $this->line('1', '100');
        $this->load([$this->row('1', '120')])->assertSessionHasNoErrors();
        $this->post(route('estimates.upload', $this->project->id), ['file' => $this->workbook([$this->row('1', '5')], 'S-2')])->assertSessionHasNoErrors();
        [$renewal, $first] = [ImportDraft::whereNotNull('estimate_id')->sole(), ImportDraft::whereNull('estimate_id')->sole()];
        // A file that came for the next version never becomes an estimate of its own.
        $this->get(route('estimates.preview', $renewal->id))->assertNotFound();
        $this->post(route('estimates.store', $renewal->id))->assertNotFound();
        $this->post(route('estimates.store', $first->id), ['number' => 'S-2', 'vat' => 'ƏDV-siz'])->assertSessionHasNoErrors();
        $this->load([$this->row('1', '130')])->assertSessionHasNoErrors();
        $this->assertSame([1, 1], [ImportDraft::count(), count(Storage::allFiles('drafts'))]);
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame([['B01-001' => '130'], ['B01-001' => '5']], $this->project->estimates()->get()->map(fn (Estimate $estimate) => $this->present($estimate))->all());
    }

    public function test_to_load_an_estimate_is_the_main_thing_only_where_there_is_none(): void
    {
        $empty = Project::create(['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'active']);
        $empty->members()->attach($this->people['estimator']);
        $button = fn (Project $project, string $look) => '<a class="btn '.$look.'" href="'.route('estimates.create', $project->id).'">Smeta yüklə</a>';
        $this->switchTo('estimator')->get(route('projects.show', $empty->id))->assertOk()->assertSee($button($empty, ''), false);
        $this->get(route('projects.show', $this->project->id))->assertOk()->assertSee($button($this->project, 'quiet'), false);
    }

    /** Loaded as one more estimate, a corrected one stands twice in the sums, in the percent and in what is to be bought. */
    public function test_a_corrected_file_loaded_as_one_more_estimate_is_shown_the_way_to_the_new_version(): void
    {
        [$upload, $renew] = [route('estimates.create', $this->project->id), route('estimates.renew', $this->estimate->id)];
        // There is nothing to correct yet.
        $this->switchTo('estimator')->get($upload)->assertOk()->assertDontSee('artıq smeta var');
        $this->line('1', '500');
        $this->line('2', '200', more: ['name' => 'Suvaq']);
        $this->line('4', '9', more: ['name' => 'Köhnə qapı', 'removed_in' => 2]);
        $this->get($upload)->assertOk()->assertSee('Bu layihədə artıq smeta var.')->assertSee('<a href="'.$renew.'">Smeta S-1</a>', false);

        $checked = function (array $rows, string $number): string {
            $this->post(route('estimates.upload', $this->project->id), ['file' => $this->workbook($rows, $number)])->assertSessionHasNoErrors();

            return $this->said($this->get(route('estimates.preview', ImportDraft::sole()->id))->assertOk()->assertSee('Səhv tapılmadı'));
        };
        // Another estimate begins at 1 too, and what S-1 does not have any more is counted once.
        $other = [$this->row('1', '300', ['name' => 'Kabel', 'unit' => 'm']), $this->row('4', '9', ['name' => 'Köhnə qapı']), $this->row('2', '200', ['name' => 'Suvaq'], 'B02')];
        $this->assertStringNotContainsString('artıq var', $checked($other, 'E-1'));
        // The number and the name are the same, however they are written.
        $page = $checked([$this->row('001', '520', ['name' => 'DAM ÖRTÜYÜ']), $this->row('2', '200', ['name' => 'Suvaq']), $this->row('3', '5', ['name' => 'Qapı', 'unit' => 'ədəd'])], 'S-1 düzəliş');
        $this->assertStringContainsString('2 mövqe S-1 smetasında artıq var. Bu fayl onun düzəlişidirsə, onu “Yeni versiya” ilə yükləyin', $page);
        $this->get(route('estimates.preview', ImportDraft::sole()->id))->assertSee('<a href="'.$renew.'">“Yeni versiya” ilə yükləyin</a>: yoxsa həmin mövqelər iki dəfə hesablanacaq.', false);
        // A person knows better: the button is still there.
        $this->post(route('estimates.store', ImportDraft::sole()->id), ['number' => 'S-1 düzəliş', 'vat' => 'ƏDV-siz'])->assertSessionHas('success', 'Smeta saxlanıldı.');
        $this->assertSame(2, $this->project->estimates()->count());
    }

    public function test_new_buildings_come_with_the_file(): void
    {
        $this->line('1', '100');
        $page = $this->compared([$this->row('1', '100'), $this->row('1', '5', site: 'B02')]);
        $this->assertStringContainsString('Yeni binalar yaradılacaq: B02 Bina 2', $page);
        $this->keep()->assertSessionHasNoErrors();
        $this->assertSame(['B01-001' => '100', 'B02-001' => '5'], $this->present());
        $this->assertSame('Bina 2', $this->project->sites()->where('code', 'B02')->value('name'));
    }

    private function exported(Estimate $estimate): UploadedFile
    {
        $path = $this->tempFile();
        file_put_contents($path, $this->get(route('estimates.excel', $estimate->id))->assertOk()->streamedContent());

        return new UploadedFile($path, 'smeta.xlsx', null, null, true);
    }

    public function test_the_present_version_goes_to_excel_and_comes_back_the_same(): void
    {
        $this->project->update(['name' => '=1+1']);
        $this->estimate->update(['dated_on' => '2026-11-30']);
        $this->line('014', '10.1234', more: ['name' => '=SUM(A1:A9)', 'spec' => '+994', 'note' => '@qeyd', 'purchase_price' => null, 'labor_price' => '0', 'sale_price' => '0.0005']);
        $this->line('1.10', '99999999.9999', 'UM', ['kind' => 'work', 'purchase_price' => null, 'section' => '007', 'unit' => '1000 m³']);
        $this->line('15', '3', 'B02', ['kind' => 'material', 'sale_price' => '12345678.9012']);
        $this->switchTo('estimator');
        $answer = $this->get(route('estimates.excel', $this->estimate->id))->assertOk();
        $this->assertStringContainsString("{$this->project->code}_smeta_s-1_v1.xlsx", $answer->headers->get('content-disposition'));
        $this->assertStringContainsString('no-store', $answer->headers->get('cache-control'));
        $page = $this->compared($this->exported($this->estimate));
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $page);
        $this->assertStringContainsString('Dəyişən 0 Yeni nömrə 0 Yeni 0 Çıxarılan 0 Dəyişmir 3', $page);
        $draft = ImportDraft::sole();
        $this->assertSame([[], 'S-1', '2026-11-30', 'ƏDV-siz'], [$draft->data['errors'], $draft->data['info']['number'], $draft->data['info']['dated_on'], $draft->data['info']['vat']]);
        // What a person typed is a text in Excel, whatever it looks like.
        $book = IOFactory::load($this->exported($this->estimate)->getRealPath());
        $this->assertSame(['=SUM(A1:A9)', false, '=1+1', false], [$book->getSheetByName('Smeta')->getCell('D2')->getValue(), $book->getSheetByName('Smeta')->getCell('D2')->isFormula(), $book->getSheetByName('Layihə')->getCell('B3')->getValue(), $book->getSheetByName('Layihə')->getCell('B3')->isFormula()]);
        // It stays one if somebody presses Enter in that cell.
        $this->assertSame([true, false], [$book->getSheetByName('Smeta')->getStyle('D2')->getQuotePrefix(), $book->getSheetByName('Smeta')->getStyle('D3')->getQuotePrefix()]);
    }

    private function lineForm(Estimate $estimate, string $name): array
    {
        return ['site_id' => $estimate->project->sites()->where('code', 'UM')->value('id'), 'section' => 'Hasar', 'name' => $name, 'spec' => '', 'kind' => 'both', 'unit' => 'ədəd', 'quantity' => '40', 'sale_price' => '', 'purchase_price' => '25,5', 'labor_price' => ''];
    }

    /** An estimate of a tender without a file, typed line by line. */
    private function typed(array $names): Estimate
    {
        $tender = $this->tender();
        $this->switchTo('estimator')->post(route('estimates.blank', $tender->id), ['number' => 'Ə-1/2026', 'dated_on' => '2026-12-23', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $estimate = $tender->estimates()->where('number', 'Ə-1/2026')->sole();
        foreach ($names as $name) {
            $this->post(route('estimates.line', $estimate->id), $this->lineForm($estimate, $name))->assertSessionHasNoErrors();
        }

        return $estimate;
    }

    /** The same line as in the file. */
    private function fromForm(string $seq, string $name, string $quantity = '40'): array
    {
        return $this->row($seq, $quantity, ['section' => 'Hasar', 'name' => $name, 'unit' => 'ədəd', 'sale_price' => null, 'purchase_price' => '25.5', 'labor_price' => null], 'UM');
    }

    public function test_an_estimate_typed_by_hand_goes_on_in_excel(): void
    {
        $typed = $this->typed([]);
        // There is nothing to compare with yet.
        $this->get(route('estimates.show', $typed->id))->assertOk()->assertDontSee('Yeni versiya');
        // A text pasted from Word comes with double and fixed spaces.
        foreach (['Beton  dirək', "Məftil\u{00A0}3 mm"] as $name) {
            $this->post(route('estimates.line', $typed->id), $this->lineForm($typed, $name))->assertSessionHasNoErrors();
        }
        $this->assertSame(['Beton dirək', 'Məftil 3 mm'], $typed->lines()->pluck('name')->all());
        $this->get(route('estimates.renew', $typed->id))->assertOk()->assertSee('mövqelər yalnız Excel faylı ilə dəyişəcək');
        $this->assertStringContainsString('Bu fayl smetada heç nəyi dəyişmir', $this->compared($this->exported($typed), $typed));

        $file = $this->exported($typed);
        $book = IOFactory::load($file->getRealPath());
        $book->getSheetByName('Smeta')->setCellValue('H2', 45);
        IOFactory::createWriter($book, 'Xlsx')->setPreCalculateFormulas(false)->save($file->getRealPath());
        $this->renewed($file, estimate: $typed);
        $this->assertSame([['UM-001' => '45', 'UM-002' => '40'], 2, 'update', false], [$this->present($typed), $typed->version, $typed->origin, $typed->isHandmade()]);
        $this->get(route('estimates.show', $typed->id))->assertOk()->assertSee('Excel faylı')->assertDontSee('Mövqe əlavə et');
        // The first version was typed, so there is no file of it.
        $this->get(route('estimates.version', [$typed->id, 1]))->assertOk()->assertSee('Yazdı: Estimator')->assertDontSee('Excel faylı');
        $this->get(route('estimates.file', [$typed->id, 1]))->assertNotFound();
        // Whoever still has the form of a line open is told why it does not work any more, and what was typed there is said once more.
        $this->get(route('estimates.line', $typed->id))->assertRedirect(route('estimates.show', $typed->id))->assertSessionHas('warning', Estimate::FROM_FILE);
        $this->post(route('estimates.line', $typed->id), [...$this->lineForm($typed, 'Qapı'), 'spec' => 'EI 60'])->assertRedirect(route('estimates.show', $typed->id))
            ->assertSessionHas('warning', Estimate::FROM_FILE.' Yazdığınız mövqe saxlanılmadı: Qapı, EI 60, 40 ədəd.');
        $this->put(route('estimates.line.edit', [$typed->id, $typed->lines()->first()->id]), $this->lineForm($typed, 'Dirək'))->assertRedirect(route('estimates.show', $typed->id));
        $this->assertSame(['Beton dirək', 'Məftil 3 mm'], $typed->lines()->pluck('name')->all());
        // One that came as a file never had such a form.
        $this->get(route('estimates.line', $this->estimate->id))->assertNotFound();
    }

    public function test_a_line_typed_while_a_file_is_being_saved_does_not_get_into_it(): void
    {
        $typed = $this->typed(['Beton dirək', 'Məftil']);
        $line = $typed->lines()->get()->last();
        $this->load([$this->fromForm('1', 'Beton dirək', '45'), $this->fromForm('2', 'Məftil')], $typed)->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        // A colleague presses "save" a moment earlier. It is undone together with the refused press here, so each one starts from the same place.
        $colleague = fn () => $this->meanwhile(fn () => app(Estimates::class)->renew(Estimate::findOrFail($typed->id), $draft, $this->people['director'], ['dated_on' => null, 'note' => null], fn () => null));
        $this->switchTo('estimator');
        $form = $this->lineForm($typed, 'Qapı');
        $address = route('estimates.line.edit', [$typed->id, $line->id]);
        foreach ([
            fn () => $this->post(route('estimates.line', $typed->id), $form), fn () => $this->put($address, [...$form, 'version' => $this->versionOf($address)]), fn () => $this->delete($address),
            fn () => $this->put(route('estimates.edit', $typed->id), ['number' => 'Ə-2', 'dated_on' => '2026-12-23', 'vat' => 'ƏDV ilə']),
        ] as $press) {
            $colleague();
            $press()->assertSessionHasErrors(['project' => Estimate::FROM_FILE]);
            $this->assertSame([['Beton dirək', 'Məftil'], 'Ə-1/2026'], [$typed->lines()->pluck('name')->all(), $typed->refresh()->number]);
        }
    }

    public function test_an_estimate_longer_than_the_template_goes_to_excel_whole(): void
    {
        $line = $this->line('1', '1.5');
        foreach (range(1, 60) as $n) {
            $this->project->sites()->create(['code' => sprintf('C%02d', $n), 'name' => "Ev {$n}"]);
        }
        foreach (array_chunk(range(2, 1100), 100) as $chunk) {
            EstimateLine::insert(array_map(fn (int $n) => [...$line->getAttributes(), 'id' => $line->id + $n, 'position' => $n, 'seq' => (string) $n], $chunk));
        }
        $this->switchTo('estimator');
        $file = $this->exported($this->estimate);
        $this->assertStringContainsString('Yeni nömrə 0 Yeni 0 Çıxarılan 0 Dəyişmir 1100', $this->compared($file));
        $book = IOFactory::load($file->getRealPath());
        [$sheet, $info] = [$book->getSheetByName('Smeta'), $book->getSheetByName('Layihə')];
        // The checks and the sums of the template go on below the row where it used to end, and count all buildings.
        $this->assertSame('Cəmi', (string) $info->getCell('A85')->getValue());
        $this->assertStringContainsString('1050', $sheet->getCell('L1050')->getValue());
        $this->assertStringContainsString('$A$84', $sheet->getCell('N1050')->getValue());
        $this->assertSame(['1.5', '#,##0.00##'], [(string) $sheet->getCell('H1050')->getValue(), $sheet->getStyle('H1050')->getNumberFormat()->getFormatCode()]);
        foreach (range('A', 'N') as $column) {
            $this->assertEquals($sheet->getStyle("{$column}50")->exportArray(), $sheet->getStyle("{$column}1050")->exportArray(), $column);
        }
        $this->assertSame(['Bina B01', 'Ev 60'], [$info->getCell('B14')->getValue(), $info->getCell('B74')->getValue()]);
        // 1100 × 1,5 × 22
        $this->assertSame('36300', (string) round($info->getCell('D85')->getCalculatedValue(), 2));
        $lists = array_keys($sheet->getDataValidationCollection());
        $this->assertNotEmpty($lists);
        foreach ($lists as $range) {
            $this->assertStringContainsString('1301', $range);
        }
        // There is room for one more building, and it is found that far down.
        $info->setCellValue('A75', 'D01')->setCellValue('B75', 'Qarovul evi');
        foreach (['A' => 1, 'B' => 'D01', 'C' => 'Dam işləri', 'D' => 'Dam örtüyü', 'F' => 'İş və material', 'G' => 'm²', 'H' => 30, 'I' => 22] as $column => $value) {
            $sheet->setCellValue("{$column}1102", $value);
        }
        IOFactory::createWriter($book, 'Xlsx')->setPreCalculateFormulas(false)->save($file->getRealPath());
        $this->assertStringContainsString('Yeni binalar yaradılacaq: D01 Qarovul evi', $this->compared($file));
    }

    public function test_the_same_number_may_be_in_the_removed_and_in_the_present(): void
    {
        $this->line('1', '100');
        $this->renewed([$this->row('1', '5', ['name' => 'Novça', 'unit' => 'm'])]);
        $this->assertSame([['B01-001' => '5'], ['1']], [$this->present(), $this->estimate->removedLines()->pluck('seq')->all()]);
        // Two present ones cannot share it, whoever writes them.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        $this->line('1', '7', more: ['name' => 'Qapı']);
    }

    public function test_long_lists_are_shown_in_pages_and_choices_on_other_pages_stay(): void
    {
        // 60 twins and 61 rows for them: the system cannot tell them apart, so every one has a question.
        foreach (range(1, 60) as $n) {
            $this->line((string) $n, (string) $n, more: ['name' => 'Boru']);
        }
        $lines = $this->estimate->lines()->pluck('id')->all();
        $this->load(array_map(fn (int $n) => $this->row((string) (100 + $n), (string) (1000 + $n), ['name' => 'Boru']), range(1, 61)))->assertSessionHasNoErrors();
        $this->assertSame([50, 11], [substr_count($this->get($this->url())->getContent(), '<select'), substr_count($this->get($this->url().'?yeni=2')->getContent(), '<select')]);
        $this->post($this->url(), ['action' => 'link', 'links' => ['0' => $lines[0]]])->assertSessionHas('success');
        $this->post($this->url().'?yeni=2', ['action' => 'link', 'links' => ['55' => $lines[55], '56' => '0']])->assertSessionHas('success')->assertRedirect($this->url().'?yeni=2');
        // The 57th was new before the press and is new after it.
        $this->assertSame([0 => $lines[0], 55 => $lines[55]], array_map(intval(...), ImportDraft::sole()->data['links']));
        $this->keep()->assertSessionHas('success', 'Versiya 2 saxlanıldı. Dəyişən: 0, nömrəsi dəyişən: 2, yeni: 59, çıxarılan: 58.');
        $this->assertSame(['101', '156'], EstimateLine::findMany([$lines[0], $lines[55]])->pluck('seq')->all());
        // The list of what is gone has pages of its own.
        $this->get(route('estimates.show', $this->estimate->id))->assertOk()->assertSee('Boru');
    }

    public function test_choices_that_are_not_a_list_are_refused(): void
    {
        $this->line('1', '100');
        $this->load([$this->row('9', '1', ['name' => 'Novça'])])->assertSessionHasNoErrors();
        $this->post($this->url(), ['action' => 'link', 'links' => 'x'])->assertStatus(400);
        $this->post($this->url(), ['action' => 'link', 'links' => ['0' => ['1']]])->assertStatus(400);
        $this->post($this->url(), ['action' => ['save']])->assertStatus(400);
        // Rows that the file does not have, and rows that need no choice, are left alone.
        $this->post($this->url(), ['action' => 'link', 'links' => ['77' => '1', 'abc' => '1']])->assertSessionHasNoErrors();
        $this->assertSame([], ImportDraft::sole()->data['links'] ?? []);
        $this->keep(['note' => Str::repeat('a', 301)])->assertSessionHasErrors('note');
        $this->keep(['dated_on' => '2026-13-45'])->assertSessionHasErrors('dated_on');
        $this->assertSame(1, $this->estimate->refresh()->version);
    }
}
