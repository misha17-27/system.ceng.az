<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\LogEntry;
use App\Models\Project;
use App\Models\Receipt;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Money\Billing;
use App\Support\Money\Debts;
use App\Support\Role;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsProject;
use Tests\TestCase;

/** Invoices: from the paper to the debt, the price and the comparison with what has arrived. */
class InvoicesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function secondProject(): Project
    {
        $project = $this->makeProject('Xəstəxana');
        $project->members()->attach(array_column($this->people, 'id'));

        return $project;
    }

    /** An invoice made with the button of this receipt, so that its line is about this very delivery. */
    private function billed(Receipt $receipt, string $quantity, string $price): Invoice
    {
        $invoice = $this->invoice([], ['total' => (string) BigDecimal::of($quantity)->multipliedBy($price)], post: false);
        $this->post(route('invoices.save', $invoice->id), ['action' => "receipt-{$receipt->id}"])->assertSessionHas('success');
        $this->post(route('invoices.save', $invoice->id), ['action' => 'post', 'lines' => [$invoice->lines()->sole()->id => ['quantity' => $quantity, 'price' => $price]]])->assertSessionHasNoErrors();

        return $invoice->refresh();
    }

    private function sendBack(EstimateLine $item, Receipt $receipt, string $quantity, int $daysAgo = 0): void
    {
        $this->move($item, 'techizatciya', $quantity, ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu', 'happened_on' => today()->subDays($daysAgo)->format('Y-m-d')])->assertSessionHasNoErrors();
    }

    /** @return array<string> what a new draft would offer to invoice, by receipt */
    private function offered(): array
    {
        $draft = $this->invoice([], ['total' => '1'], post: false);
        $offered = app(Billing::class)->unbilled($draft, [$this->project->id])->sortBy('id')->map(fn ($line) => qty($line->left))->values()->all();
        $this->delete(route('invoices.drop', $draft->id));

        return $offered;
    }

    // From the paper to the debt

    /** Who pays has to see how much of the debt cannot wait any more. These are the invoices that the list and the panel call overdue, each project with its own part. */
    public function test_the_card_of_a_supplier_says_how_much_of_the_debt_is_overdue(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('1', '1000', project: $other = $this->secondProject())];
        $about = fn (string $number, ?int $days) => ['number' => $number, 'dated_on' => today()->subDays(40)->format('Y-m-d'), 'due_on' => $days === null ? '' : today()->addDays($days)->format('Y-m-d')];
        $this->invoice([[$a, '100', '10']], $about('GEC-1', -1));
        $this->invoice([[$a, '20', '10']], $about('BU-GUN', 0));
        $this->invoice([[$a, '5', '10']], $about('GUNSUZ', null));
        $this->invoice([[$a, '10', '10'], [$b, '10', '16']], $about('GEC-2', -7));
        $bank = $this->account();
        $this->paid($bank, '300');
        $table = function (string $who): string {
            // Beside the heading stands the button to the statement, whose name begins with the same word.
            $said = explode('Hesablaşma', str_replace('Hesablaşma çıxarışı', '', $this->said($this->switchTo($who)->get(route('suppliers.show', $this->supplier->id))->assertOk())), 2)[1];

            return trim(explode('Ödəniş yaz', explode('İnvoyslar İnvoys №', $said)[0])[0]);
        };
        $head = 'Layihə İnvoyslar, AZN Qaytarılan material Ödənilib Borc Avans ';
        // 700 of the first one and both parts of the last one. What is to be paid today is still in time.
        [$second, $sum] = ['L-002 Xəstəxana 160,00 0,00 0,00 160,00 vaxtı keçib: 160,00 0,00', fn (string $late) => "Cəmi 1 510,00 0,00 300,00 1 210,00 vaxtı keçib: {$late} 0,00"];
        foreach (['finance', 'director', 'buyer'] as $who) {
            $this->assertSame("{$head}L-001 Məktəb 1 350,00 0,00 300,00 1 050,00 vaxtı keçib: 800,00 0,00 {$second} {$sum('960,00')}", $table($who), $who);
        }
        $list = $this->switchTo('finance')->get(route('invoices', ['hal' => 'gecikir']))->viewData('invoices');
        $this->assertSame(['960.00', ['GEC-1', 'GEC-2']], [(string) Debts::sum($list->pluck('left')), $list->pluck('invoice.number')->sort()->values()->all()]);
        foreach ([$this->project->id => ['GEC-2', 'GEC-1'], $other->id => ['GEC-2']] as $project => $numbers) {
            preg_match_all('/İnvoys № (\S+), Metal MMC Ödəniş vaxtı keçib/u', $this->said($this->switchTo('director')->get(route('panel.show', [$project, 'gecikme']))->assertOk()), $found);
            $this->assertEqualsCanonicalizing($numbers, $found[1]);
        }
        $this->assertSame('Məbləğlər sizə açıq deyil.', $table('manager'));

        // A day later the second one is late too.
        $this->travel(1)->days();
        $this->assertStringEndsWith("{$second} {$sum('1 160,00')}", $table('finance'));
        // Whoever works on one of them only reads about that one, and what is paid is not late.
        $this->project->members()->detach($this->people['finance']);
        $this->assertSame($head.$second, $table('finance'));
        $this->paid($bank, '160');
        $this->assertSame("{$head}L-002 Xəstəxana 160,00 0,00 160,00 0,00 0,00", $table('finance'));
    }

    public function test_debt_is_counted_apart_for_every_project(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('1', '1000', project: $other = $this->secondProject())];
        $this->invoice([[$a, '100', '14']], ['dated_on' => today()->subDays(3)->format('Y-m-d')]);
        $this->invoice([[$a, '100', '10']]);
        $this->invoice([[$b, '100', '16']]);
        $bank = $this->account();
        $this->paid($bank, '1000', more: ['rows' => [Invoice::min('id').'-'.$this->project->id => '1000']]);
        $this->paid($bank, '500', more: ['rows' => [Invoice::max('id').'-'.$other->id => '500']]);

        $this->assertNumbers(['2400', '1000', '1400', '0'], [$this->debt()->invoiced, $this->debt()->paid, $this->debt()->debt(), $this->debt()->advance]);
        $this->assertNumbers(['1600', '500', '1100', '0'], [$this->debt($other)->invoiced, $this->debt($other)->paid, $this->debt($other)->debt(), $this->debt($other)->advance]);
        $this->switchTo('finance')->get(route('suppliers.show', $this->supplier->id))->assertOk()
            ->assertSee(azn('1400'))->assertSee(azn('1100'))->assertSee(azn('2500'));
    }

    public function test_an_invoice_paid_too_much_leaves_an_advance(): void
    {
        $this->invoice([[$this->line('1', '1000'), '100', '10']]);
        $bank = $this->account();
        $this->pay($bank, '1200')->assertSessionHasErrors(['advance_project_id']);
        $this->paid($bank, '1200', more: ['advance_project_id' => $this->project->id]);

        $this->assertNumbers(['0', '200'], [$this->debt()->debt(), $this->debt()->advance]);
        $this->get(route('suppliers.show', $this->supplier->id))->assertSee(azn('200'));
    }

    public function test_an_advance_pays_for_the_next_invoice_of_the_same_project_only(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('1', '1000', project: $other = $this->secondProject())];
        $this->paid($this->account(), '300', more: ['advance_project_id' => $this->project->id]);
        $this->invoice([[$b, '10', '10']]);
        $this->assertNumbers(['300', '100'], [$this->debt()->advance, $this->debt($other)->debt()]);
        $this->invoice([[$a, '10', '20']]);
        $this->assertNumbers(['0', '100'], [$this->debt()->debt(), $this->debt()->advance]);
        $this->invoice([[$a, '10', '25']]);
        $this->assertNumbers(['150', '0'], [$this->debt()->debt(), $this->debt()->advance]);
    }

    public function test_the_lines_must_add_up_to_the_total_of_the_paper(): void
    {
        $line = $this->line('1', '1000');
        $invoice = $this->invoice([[$line, '100', '10']], ['total' => '1050', 'discount' => '50', 'delivery' => '20'], post: false);
        $this->assertStringContainsString(azn('80'), $this->from(route('invoices.show', $invoice->id))->followingRedirects()->postInvoice($invoice)->assertOk()->assertSee('Hesablanan yekun '.azn('970'))->getContent());
        $this->assertSame('draft', $invoice->refresh()->status);
        $this->assertTrue($this->debt()->debt()->isZero());

        $this->put(route('invoices.edit', $invoice->id), [...$this->invoiceForm('970', ['number' => $invoice->number, 'discount' => '50', 'delivery' => '20']), 'file' => null])->assertSessionHasNoErrors();
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertSame('posted', $invoice->refresh()->status);
        $this->assertNumbers(['970'], [$this->debt()->debt()]);
    }

    public function test_discount_and_delivery_are_shared_by_value_and_the_odd_qepik_goes_to_the_largest_line(): void
    {
        $split = fn (string $whole, array $sums) => array_map(strval(...), Billing::split($whole, array_map(BigDecimal::of(...), $sums)));
        $this->assertSame(['3.34', '3.33', '3.33'], $split('10', ['100', '100', '100']));
        $this->assertSame(['1.43', '7.14', '1.43'], $split('10', ['100', '500', '100']));
        $this->assertSame(['0.00', '0.01', '0.00'], $split('0.01', ['100', '200', '100']));
        $this->assertSame(['5.00', '0.00'], $split('5', ['0', '0']));

        [$a, $b] = [$this->line('1', '1000'), $this->line('1', '1000', project: $other = $this->secondProject())];
        $invoice = $this->invoice([[$a, '3', '33.33'], [$b, '7', '14.29'], [$a, '1', '100']], ['discount' => '10', 'delivery' => '0.05']);
        $this->assertSame('290.07', $invoice->total);
        $this->assertTrue($this->debt()->debt()->plus($this->debt($other)->debt())->isEqualTo($invoice->total));
        $this->assertSame(['10.00', '0.05'], [(string) Debts::sum($invoice->lines->pluck('discount')), (string) Debts::sum($invoice->lines->pluck('delivery'))]);
        $this->assertSame(1, LogEntry::where('text', 'like', '%təsdiqləndi%')->whereNull('project_id')->count());
    }

    /** Whatever the numbers are, the projects always add up to the paper. */
    public function test_random_shares_always_add_up(): void
    {
        mt_srand(20261223);
        for ($i = 0; $i < 500; $i++) {
            $sums = array_map(fn () => BigDecimal::ofUnscaledValue(mt_rand(0, 9) ? mt_rand(1, 5000000) : 0, 2), range(1, mt_rand(1, 12)));
            $whole = BigDecimal::ofUnscaledValue(mt_rand(0, 90000), 2);
            $this->assertTrue(Debts::sum(Billing::split($whole, $sums))->isEqualTo($whole));
        }
    }

    public function test_the_paper_itself_is_required_and_judged_by_its_content(): void
    {
        $this->switchTo('finance');
        foreach ([null, $this->upload('invoys.pdf', 'salam'), $this->upload('invoys.jpg', '<?php echo 1;')] as $file) {
            $this->post(route('invoices.create'), $this->invoiceForm('100', ['file' => $file]))->assertSessionHasErrors('file');
        }
        $this->assertSame(0, Invoice::count());
        $this->post(route('invoices.create'), $this->invoiceForm('100', ['file' => $this->upload('invoys.pdf', "%PDF-1.4\n%âãÏÓ\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF")]))->assertSessionHasNoErrors();
        $this->assertSame('application/pdf', Attachment::sole()->mime);
    }

    public function test_the_head_is_checked(): void
    {
        $this->switchTo('finance');
        foreach ([
            'supplier_id' => ['supplier_id' => 999999999], 'number' => ['number' => ''], 'dated_on' => ['dated_on' => today()->addDay()->format('Y-m-d')],
            'due_on' => ['due_on' => today()->subDay()->format('Y-m-d')], 'total' => ['total' => '0'], 'discount' => ['discount' => '-1'], 'delivery' => ['delivery' => '1,234'],
        ] as $field => $wrong) {
            $this->post(route('invoices.create'), $this->invoiceForm('100', $wrong))->assertSessionHasErrors($field);
        }
        $this->assertSame(0, Invoice::count());
    }

    public function test_the_due_day_comes_from_the_supplier_unless_it_is_typed(): void
    {
        $this->supplier->update(['payment_days' => 30]);
        $line = $this->line('1', '1000');
        $this->assertSame(today()->addDays(30)->format('Y-m-d'), $this->invoice([[$line, '1', '10']])->due_on->format('Y-m-d'));
        $this->assertSame(today()->addDays(5)->format('Y-m-d'), $this->invoice([[$line, '1', '10']], ['due_on' => today()->addDays(5)->format('Y-m-d')])->due_on->format('Y-m-d'));
        $this->supplier->update(['payment_days' => null]);
        $this->assertNull($this->invoice([[$line, '1', '10']])->due_on);
    }

    public function test_a_line_without_a_price_stops_posting_and_an_empty_one_is_dropped(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('2', '1000')];
        $receipt = $this->bring($a, '10');
        $invoice = $this->invoice([[$b, '5', '20']], ['total' => '100'], post: false);
        $this->post(route('invoices.save', $invoice->id), ['action' => "receipt-{$receipt->id}"])->assertSessionHasNoErrors();
        $line = $invoice->lines()->whereNotNull('receipt_line_id')->sole();
        $this->assertNull($line->price);
        $this->postInvoice($invoice)->assertSessionHasErrors("lines.{$line->id}.price");
        $line->update(['quantity' => '0']);
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertSame([$b->id], $invoice->lines()->pluck('estimate_line_id')->all());
    }

    // The same number twice

    public function test_a_repeated_number_warns_and_links_to_the_first_invoice(): void
    {
        $line = $this->line('1', '1000');
        $first = $this->invoice([[$line, '10', '10']], ['number' => 'AB-15']);
        $second = $this->invoice([[$line, '10', '10']], ['number' => ' ab-15 '], post: false);
        $this->get(route('invoices.show', $second->id))->assertOk()->assertSee('eyni nömrəli')->assertSee(route('invoices.show', $first->id));
        $this->postInvoice($second)->assertSessionHasErrors('same');
        $this->assertSame('draft', $second->refresh()->status);
        // It is a warning and not a ban: two different papers may have one number.
        $this->postInvoice($second, ['confirm_same' => '1'])->assertSessionHasNoErrors();
        $this->assertNumbers(['200'], [$this->debt()->debt()]);
    }

    public function test_the_number_of_another_supplier_or_of_a_cancelled_invoice_does_not_warn(): void
    {
        $line = $this->line('1', '1000');
        $other = Supplier::create(['name' => 'Beton MMC']);
        $this->invoice([[$line, '10', '10']], ['number' => '15', 'supplier_id' => $other->id]);
        $cancelled = $this->invoice([[$line, '10', '10']], ['number' => '15']);
        $this->post(route('invoices.cancel', $cancelled->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $new = $this->invoice([[$line, '10', '10']], ['number' => '15'], post: false);
        $this->get(route('invoices.show', $new->id))->assertDontSee('eyni nömrəli');
        $this->postInvoice($new)->assertSessionHasNoErrors();
    }

    // What has arrived

    public function test_receipts_without_an_invoice_are_offered_and_added_once(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('2', '1000')];
        $receipt = $this->receive($this->buy([[$this->decided($a, '100'), '100', '9'], [$this->decided($b, '50'), '50', '4']]), '100', '30');
        $this->move($a, 'techizatciya', '10', ['receipt_line_id' => $receipt->lines()->first()->id, 'reason' => 'Qırıq'])->assertSessionHasNoErrors();
        $invoice = $this->invoice([], ['total' => '930'], post: false);
        $this->get(route('invoices.show', $invoice->id))->assertSee('invoysu yoxdur')->assertSee('receipt-'.$receipt->id, false);
        $add = fn () => $this->post(route('invoices.save', $invoice->id), ['action' => "receipt-{$receipt->id}"]);
        $add()->assertSessionHas('success');
        $add()->assertSessionHas('warning');
        // 100 came and 10 went back; the price is the one of the order.
        $this->assertSame([['90.0000', '9.0000'], ['30.0000', '4.0000']], $invoice->lines()->get()->map(fn ($line) => [$line->quantity, $line->price])->all());
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertNumbers(['930'], [$this->debt()->debt()]);
        $next = $this->invoice([], ['total' => '1'], post: false);
        $this->get(route('invoices.show', $next->id))->assertDontSee('invoysu yoxdur');
    }

    public function test_an_invoice_is_compared_with_what_came_and_with_the_order(): void
    {
        $line = $this->line('1', '1000');
        $this->receive($this->buy([[$this->decided($line, '100'), '100', '9']]), '60');
        $invoice = $this->invoice([[$line, '100', '9.5']]);
        $found = app(Billing::class)->compare($invoice)[$invoice->lines->first()->id];
        $this->assertNumbers(['60', '40'], [$found['received'], $found['missing']]);
        $this->assertSame(['9.0000' => 'sifarişdə'], $found['agreed']);
        $this->get(route('invoices.show', $invoice->id))->assertSee('invoyslarda 100 m², gəlib 60 m²')->assertSee('40 m² qəbul edilməyib')->assertSee('sifarişdə qiymət: 9,00');
        // Another invoice for the same material: the two are compared with the goods together.
        $draft = $this->invoice([[$line, '10', '9']], post: false);
        $found = app(Billing::class)->compare($draft)[$draft->lines->first()->id];
        $this->assertNumbers(['110', '60', '50'], [$found['billed'], $found['received'], $found['missing']]);
        // The manager sees that the goods are missing, but not one price.
        $this->switchTo('manager')->get(route('invoices.show', $invoice->id))->assertSee('40 m² qəbul edilməyib')->assertDontSee('sifarişdə qiymət')->assertDontSee('9,50')->assertDontSee(azn('950'));
    }

    public function test_a_price_other_than_at_the_receipt_is_shown(): void
    {
        $line = $this->line('1', '1000');
        $receipt = $this->bring($line, '100', '10');
        $invoice = $this->billed($receipt, '100', '12');
        $this->get(route('invoices.show', $invoice->id))->assertSee('qəbulda qiymət: 10,00')->assertDontSee('sifarişdə qiymət');
        $this->switchTo('manager')->get(route('invoices.show', $invoice->id))->assertOk()->assertDontSee('10,00');
        // A typed line is compared with the goods it is about, and the same price needs no words.
        $this->bring($line, '10', '11');
        $this->get(route('invoices.show', $this->invoice([[$line, '10', '11']])->id))->assertDontSee('qiymət: ');
    }

    /** Whoever multiplies it by the quantity has to get the sum that stands beside it. */
    public function test_a_price_of_a_unit_keeps_its_third_digit(): void
    {
        $line = $this->line('1', '1000');
        $priced = $this->bring($line, '100', '10.125');
        $this->switchTo('pricer')->get(route('receipts.show', $priced->id))->assertSee('10,125')->assertDontSee('invoysdan');
        $this->billed($priced, '100', '12.125');
        $this->get(route('invoices.show', Invoice::sole()->id))->assertSee('qəbulda qiymət: 10,125');
        // What the invoice says goes before the order.
        $this->switchTo('pricer')->get(route('receipts.show', $priced->id))->assertSee('12,125')->assertDontSee('10,125')->assertSee('invoysdan');
        // Two invoices, 1 m² for 1,00 and 2 m² for 2,00 each: 5,00 for 3 m² is 1,6667.
        $receipt = $this->bring($line, '3');
        foreach (['1' => '1', '2' => '2'] as $quantity => $price) {
            $this->billed($receipt, (string) $quantity, $price);
        }
        $this->switchTo('pricer')->get(route('receipts.show', $receipt->id))->assertSee('1,6667')->assertSee('invoysdan');
    }

    public function test_an_invoice_gives_its_price_to_a_receipt_that_had_none(): void
    {
        $line = $this->line('1', '1000');
        $receipt = $this->bring($line, '10');
        $this->move($line, 'ver', '4')->assertSessionHasNoErrors();
        $this->useOnSite($line, '4');
        $this->assertNumbers(['unknown', 'unknown'], [$this->stock($line)->value(), $this->stock($line)->usedValue()]);

        $invoice = $this->invoice([], ['total' => '120'], post: false);
        $this->post(route('invoices.save', $invoice->id), ['action' => "receipt-{$receipt->id}"]);
        $invoice->lines()->sole()->update(['price' => '12']);
        // A draft says nothing yet.
        $this->assertNumbers(['unknown'], [$this->stock($line)->value()]);
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertNumbers(['12', '72', '48', '120'], [$this->stock($line)->averagePrice(), $this->stock($line)->value(), $this->stock($line)->usedValue(), $this->stock($line)->boughtValue()]);
        $this->assertNull($receipt->lines()->sole()->price);
        $this->switchTo('pricer')->get(route('receipts.show', $receipt->id))->assertSee('12,00')->assertSee('invoysdan');
        $this->switchTo('storekeeper')->get(route('receipts.show', $receipt->id))->assertDontSee('12,00');

        $this->switchTo('finance')->post(route('invoices.cancel', $invoice->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertNumbers(['unknown'], [$this->stock($line)->value()]);
    }

    /** The order says nine, and the invoice nine with the installation in it: the receipt says what the goods have cost, and where that comes from. */
    public function test_a_receipt_says_the_price_without_the_installation(): void
    {
        $line = $this->line('1', '1000');
        $receipt = $this->receive($this->ordered($line, '100', '9'), '100');
        $said = fn (string $who = 'pricer') => $this->said($this->switchTo($who)->get(route('receipts.show', $receipt->id))->assertOk());
        $this->assertStringContainsString('100 m² 9,00 Anbara', $said());
        $row = $this->invoice([[$line, '100', '9']])->lines()->sole();
        $this->divide($row, '300')->assertSessionHasNoErrors();
        $this->assertStringContainsString('100 m² 6,00 invoysdan Anbara', $said());
        $this->assertStringNotContainsString('6,00', $said('storekeeper'));
        // It is the price that the stock counts, too.
        $this->switchTo('pricer')->get(route('stock.item', [$this->project->id, $line->ref()]))->assertOk()->assertSee('600,00 AZN')->assertDontSee('900,00 AZN');
        $this->switchTo('finance')->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('100 m² 9,00 Anbara', $said());
    }

    public function test_the_price_does_not_go_to_another_supplier_or_to_the_customers_material(): void
    {
        $line = $this->line('1', '1000');
        $this->bring($line, '10', source: 'customer');
        $this->bring($line, '10', '8');
        [$mine, $this->supplier] = [$this->supplier, Supplier::create(['name' => 'Beton MMC'])];
        $this->bring($line, '10');
        $this->supplier = $mine;
        $this->invoice([[$line, '10', '20']]);
        // 10 were ordered at 8, but the invoice says 20 (step 22); what the other supplier has brought has no price, and 10 of the customer cost nothing.
        $this->assertNumbers(['20', '200'], [$this->stock($line)->averagePrice(), $this->stock($line)->boughtValue()]);
        $this->assertTrue($this->stock($line)->hasUnpriced());
    }

    public function test_every_delivery_has_the_price_of_its_own_invoice(): void
    {
        [$a, $b, $c] = [$this->line('1', '1000'), $this->line('2', '1000'), $this->line('3', '1000')];
        // The newer invoice says nothing about the goods that came before.
        $this->bring($a, '10');
        $this->invoice([[$a, '10', '10']], ['dated_on' => today()->subDays(5)->format('Y-m-d')]);
        $this->bring($a, '10');
        $this->invoice([[$a, '10', '20']]);
        $this->assertNumbers(['15', '300'], [$this->stock($a)->averagePrice(), $this->stock($a)->boughtValue()]);
        // One free unit does not make the other hundred free.
        $this->bring($b, '101');
        $this->invoice([[$b, '100', '10'], [$b, '1', '0']]);
        $this->assertNumbers(['1000', '1000'], [$this->stock($b)->value(), $this->stock($b)->boughtValue()]);
        // Two invoices for one delivery: 60 at 10 and 40 at 12.
        $receipt = $this->bring($c, '100');
        $this->billed($receipt, '60', '10');
        $this->billed($receipt, '40', '12');
        $this->assertNumbers(['10.8', '1080'], [$this->stock($c)->averagePrice(), $this->stock($c)->boughtValue()]);
    }

    public function test_a_return_to_the_supplier_takes_off_the_debt_and_the_stock(): void
    {
        $line = $this->line('1', '1000');
        $receipt = $this->bring($line, '100', '10');
        $this->invoice([[$line, '100', '10']], ['discount' => '100']);
        $this->assertNumbers(['900'], [$this->debt()->debt()]);
        $this->move($line, 'techizatciya', '20', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        // 20 of 100 went back: a fifth of what was to be paid for them, the discount included.
        $this->assertNumbers(['180', '720', '80'], [$this->debt()->returned, $this->debt()->debt(), $this->stock($line)->onHand()]);

        $this->paid($this->account(), '720');
        $this->assertNumbers(['0', '0'], [$this->debt()->debt(), $this->debt()->advance]);
        $this->move($line, 'techizatciya', '10', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        // Paid already: what comes back is an advance.
        $this->assertNumbers(['0', '90'], [$this->debt()->debt(), $this->debt()->advance]);
    }

    public function test_a_return_that_was_never_invoiced_takes_nothing_off(): void
    {
        $line = $this->line('1', '1000');
        $receipt = $this->bring($line, '100', '10');
        $this->move($line, 'techizatciya', '20', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        // The supplier has already written only what was kept.
        $this->invoice([[$line, '80', '10']]);
        $this->assertNumbers(['0', '800'], [$this->debt()->returned, $this->debt()->debt()]);
        // Of 90 invoiced 10 were returned as well.
        $this->invoice([[$line, '10', '7']]);
        $this->assertNumbers(['70', '800'], [$this->debt()->returned, $this->debt()->debt()]);
    }

    public function test_a_return_counts_although_other_goods_have_no_invoice(): void
    {
        $line = $this->line('1', '1000');
        $this->bring($line, '50');
        $receipt = $this->bring($line, '100');
        $this->billed($receipt, '100', '10');
        $this->sendBack($line, $receipt, '20');
        $this->assertNumbers(['200', '800'], [$this->debt()->returned, $this->debt()->debt()]);
        $this->bring($line, '30');
        $this->assertNumbers(['200', '800'], [$this->debt()->returned, $this->debt()->debt()]);
        $this->paid($bank = $this->account(), '800');
        // Nothing is owed any more, so whatever else is paid is an advance, and its project has to be chosen.
        $this->pay($bank, '200')->assertSessionHasErrors('advance_project_id');
        // Turned back, the return has never happened.
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'supplier_return')->sole()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '200'], [$this->debt()->returned, $this->debt()->debt()]);
    }

    public function test_returned_goods_take_off_what_they_were_invoiced_for_without_the_delivery(): void
    {
        $line = $this->line('1', '1000');
        $older = $this->bring($line, '10');
        $this->invoice([[$line, '10', '10']], ['dated_on' => today()->subDays(5)->format('Y-m-d')]);
        $newer = $this->bring($line, '10');
        $this->invoice([[$line, '10', '20']], ['delivery' => '30']);
        $this->sendBack($line, $older, '10');
        $this->assertNumbers(['100', '230'], [$this->debt()->returned, $this->debt()->debt()]);
        // The goods were brought all the same: the delivery is still owed.
        $this->sendBack($line, $newer, '10');
        $this->assertNumbers(['300', '30'], [$this->debt()->returned, $this->debt()->debt()]);
    }

    public function test_goods_that_come_after_a_return_are_offered_in_full(): void
    {
        [$tied, $typed] = [$this->line('1', '1000'), $this->line('2', '1000')];
        $receipts = [$this->bring($tied, '100'), $this->bring($typed, '100')];
        $this->billed($receipts[0], '100', '10');
        $this->invoice([[$typed, '100', '10']]);
        $this->sendBack($tied, $receipts[0], '20');
        $this->sendBack($typed, $receipts[1], '20');
        $this->assertSame([], $this->offered());
        $this->bring($tied, '50');
        $this->bring($typed, '15');
        $this->assertSame(['50', '15'], $this->offered());
        $this->assertNumbers(['400', '1600'], [$this->debt()->returned, $this->debt()->debt()]);
    }

    public function test_an_invoice_may_come_before_the_goods_or_after_a_return(): void
    {
        [$ahead, $whole, $kept] = [$this->line('1', '1000'), $this->line('2', '1000'), $this->line('3', '1000')];
        // The paper came first: the goods that follow it are in it already.
        $this->invoice([[$ahead, '100', '10']], ['dated_on' => today()->subDays(5)->format('Y-m-d')]);
        $this->bring($ahead, '60');
        $this->assertSame([], $this->offered());
        $this->bring($ahead, '50');
        $this->assertSame(['10'], $this->offered());
        $this->assertNumbers(['10', '1100'], [$this->stock($ahead)->averagePrice(), $this->stock($ahead)->boughtValue()]);
        // 100 came, 20 went back, and only then the invoice was written: for all of them or for what was kept.
        foreach ([[$whole, '100', '200'], [$kept, '80', '0']] as [$line, $quantity, $returned]) {
            $receipt = $this->bring($line, '100');
            DB::table('stock_movements')->where('receipt_line_id', $receipt->lines()->sole()->id)->update(['happened_on' => today()->subDays(4)->format('Y-m-d')]);
            $this->sendBack($line, $receipt, '20', daysAgo: 2);
            $before = $this->debt();
            $this->invoice([[$line, $quantity, '10']]);
            $this->assertNumbers([$returned, '800'], [$this->debt()->returned->minus($before->returned), $this->debt()->debt()->minus($before->debt())]);
        }
        $this->assertSame(['10'], $this->offered());
        // The paper names more than its own receipt has brought: 4 of these 10 are about the older goods.
        $line = $this->line('4', '1000');
        $this->bring($line, '10');
        $this->billed($this->bring($line, '6'), '10', '5');
        $this->assertSame(['10', '6'], $this->offered());
    }

    // Mistakes and second presses

    public function test_a_cancelled_invoice_takes_its_debt_away_and_its_payment_becomes_an_advance(): void
    {
        $line = $this->line('1', '1000');
        $invoice = $this->invoice([[$line, '100', '10']]);
        $payment = $this->paid($this->account(), '400', ["{$invoice->id}-{$this->project->id}" => '400']);
        $this->switchTo('finance')->post(route('invoices.cancel', $invoice->id), ['reason' => ''])->assertSessionHasErrorsIn('cancel', 'reason');
        $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'Başqa şirkətindir'])->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '400'], [$this->debt()->debt(), $this->debt()->advance]);
        $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Başqa şirkətindir')->assertSee($payment->title())->assertDontSee('İnvoysu ləğv et');
        $this->from(route('invoices.show', $invoice->id))->followingRedirects()->post(route('invoices.cancel', $invoice->id), ['reason' => 'Yenə'])->assertSee('artıq ləğv edilib');
        $this->assertSame('Başqa şirkətindir', $invoice->refresh()->cancel_reason);
    }

    public function test_a_posted_invoice_takes_one_more_paper_and_gives_none_away(): void
    {
        $other = $this->secondProject();
        $invoice = $this->invoice([[$this->line('1', '1000'), '10', '30'], [$this->line('1', '1000', project: $other), '10', '70']]);
        [$page, $url] = [route('invoices.show', $invoice->id), route('invoices.attach', $invoice->id)];
        $add = fn (string $name, string $who = 'finance') => $this->switchTo($who)->from($page)->post($url, ['file' => $this->picture($name)]);
        $this->get($page)->assertOk()->assertSee('Faylı əlavə et');
        $add('Səhifə 2.jpg')->assertRedirect($page)->assertSessionHas('success', 'Fayl əlavə edildi.');
        // The button was pressed twice.
        $add('Səhifə 2.jpg')->assertRedirect($page)->assertSessionHas('warning', 'Bu fayl artıq əlavə edilib.');
        $this->assertSame("{$invoice->title()}: fayl əlavə edildi: Səhifə 2.jpg", LogEntry::latest('id')->value('text'));
        $this->from($page)->followingRedirects()->post($url, [])->assertOk()->assertSee('Fayl seçin.');
        $this->project->update(['status' => 'closed']);
        $add('Səhifə 3.jpg', 'director')->assertRedirect($page)->assertSessionHas('success');
        $this->assertSame(['invoys.jpg', 'Səhifə 2.jpg', 'Səhifə 3.jpg'], $invoice->attachments()->pluck('original_name')->all());
        $this->get($page)->assertSee('Səhifə 2.jpg')->assertSee('Səhifə 3.jpg');

        foreach (['manager', 'buyer'] as $who) {
            $this->switchTo($who)->get($page)->assertOk()->assertDontSee('Faylı əlavə et');
            $add('Başqa.jpg', $who)->assertForbidden();
        }
        // Whoever does not see all of it neither opens the paper nor adds one, and a draft has a form of its own.
        $other->members()->detach($this->people['finance']);
        $this->switchTo('finance')->get($page)->assertOk()->assertDontSee('Faylı əlavə et');
        $add('Başqa.jpg')->assertNotFound();
        $other->members()->attach($this->people['finance']);
        $this->project->update(['status' => 'active']);
        $draft = $this->invoice([], ['total' => '1'], post: false);
        $this->post(route('invoices.attach', $draft->id), ['file' => $this->picture('Başqa.jpg')])->assertNotFound();
        // Meanwhile a colleague has cancelled it.
        $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->from($page)->followingRedirects()->post($url, ['file' => $this->picture('Başqa.jpg')])->assertSee('Bu invoys ləğv edilib. Ona fayl əlavə edilmir.')->assertDontSee('Faylı əlavə et');
        $this->assertSame([3, 1], [$invoice->attachments()->count(), $draft->attachments()->count()]);
    }

    public function test_the_second_press_makes_nothing_twice(): void
    {
        $line = $this->line('1', '1000');
        $this->switchTo('finance');
        $form = $this->invoiceForm('100', ['number' => '7']);
        $this->post(route('invoices.create'), $form)->assertSessionHasNoErrors();
        $invoice = Invoice::sole();
        // "Back", another number, the same file.
        $this->post(route('invoices.create'), [...$form, 'number' => '8', 'file' => $this->picture('invoys.jpg')])->assertRedirect(route('invoices.show', $invoice->id));
        $this->assertSame(['8', 1], [Invoice::sole()->number, $invoice->attachments()->count()]);

        $row = ['movqe' => $line->ref(), 'quantity' => '10', 'price' => '10', 'form_key' => $this->key()];
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), $row)->assertSessionHas('success');
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), $row)->assertSessionHas('warning');
        $this->assertSame(1, $invoice->lines()->count());

        $this->postInvoice($invoice)->assertSessionHas('success');
        $this->postInvoice($invoice)->assertSessionHas('warning', Invoice::FIXED);
        $this->post(route('invoices.create'), [...$form, 'number' => '9'])->assertSessionHas('warning', Invoice::FIXED);
        $this->post(route('invoices.save', $invoice->id), ['action' => 'remove-'.$invoice->lines()->sole()->id])->assertSessionHas('warning', Invoice::FIXED);
        $this->delete(route('invoices.drop', $invoice->id))->assertSessionHas('warning', Invoice::FIXED);
        $this->put(route('invoices.edit', $invoice->id), $this->invoiceForm('5'))->assertSessionHas('warning', Invoice::FIXED);
        $this->assertSame(['8', '100.00', 'posted', 1], [$invoice->refresh()->number, $invoice->total, $invoice->status, $invoice->lines()->count()]);
        $this->assertNumbers(['100'], [$this->debt()->debt()]);
    }

    public function test_a_draft_is_thrown_away_with_its_file_and_its_new_material(): void
    {
        $invoice = $this->invoice([], ['total' => '50'], post: false);
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), ['esas' => 'yox', 'name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $this->project->sites()->first()->id, 'extra_reason' => 'Bərkitmək üçün', 'quantity' => '5', 'price' => '10', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame(0, ExtraMaterial::waiting()->count());
        $path = Attachment::sole()->path;
        $this->delete(route('invoices.drop', $invoice->id))->assertRedirect(route('invoices'));
        $this->delete(route('invoices.drop', $invoice->id))->assertRedirect(route('invoices'))->assertSessionHasNoErrors();
        $this->assertSame([0, 0, 0], [Invoice::count(), ExtraMaterial::count(), Attachment::count()]);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_a_material_outside_the_estimate_waits_for_the_estimator_once_the_invoice_is_posted(): void
    {
        $invoice = $this->invoice([], ['total' => '50'], post: false);
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), ['esas' => 'yox', 'name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $this->project->sites()->first()->id, 'extra_reason' => 'Bərkitmək üçün', 'quantity' => '5', 'price' => '10', 'form_key' => $this->key()]);
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertSame(['Bolt'], ExtraMaterial::waiting()->pluck('name')->all());
        $this->assertNumbers(['50'], [$this->debt()->debt()]);
    }

    public function test_a_line_added_in_another_window_is_not_posted_unseen(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('2', '1000')];
        $invoice = $this->invoice([[$a, '10', '10']], ['total' => '100'], post: false);
        $seen = [$invoice->lines()->sole()->id => ['quantity' => '10', 'price' => '10']];
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), ['movqe' => $b->ref(), 'quantity' => '1', 'price' => '5', 'form_key' => $this->key()]);
        $this->post(route('invoices.save', $invoice->id), ['action' => 'post', 'lines' => $seen])->assertSessionHasErrors('lines');
        $this->post(route('invoices.save', $invoice->id), ['action' => 'keep', 'lines' => $seen])->assertSessionHasNoErrors();
        $this->assertSame(['draft', 2], [$invoice->refresh()->status, $invoice->lines()->count()]);
    }

    public function test_whoever_may_write_a_supplier_is_not_sent_to_ask_the_buyer(): void
    {
        $this->supplier->delete();
        $this->people += ['both' => $this->person('both', [Role::Storekeeper, Role::Buyer])];
        $this->project->members()->attach($this->people['both']);
        $receipt = route('receipts.create', [$this->project->id, 'menbe' => 'company']);
        foreach (['director' => [route('invoices.create'), route('payments.create')], 'both' => [$receipt]] as $who => $pages) {
            foreach ($pages as $page) {
                $this->switchTo($who)->get($page)->assertOk()->assertSee('Təchizatçı siyahısı boşdur. <a href="'.route('suppliers.create').'">Yeni təchizatçı</a> əlavə edin.', false)->assertDontSee('Satınalma mütəxəssisindən');
            }
            $this->get(route('suppliers.create'))->assertOk();
        }
        foreach (['finance' => [route('invoices.create'), route('payments.create')], 'storekeeper' => [$receipt]] as $who => $pages) {
            foreach ($pages as $page) {
                $this->switchTo($who)->get($page)->assertOk()->assertSee('Təchizatçı siyahısı boşdur. Satınalma mütəxəssisindən təchizatçını əlavə etməyi xahiş edin.')->assertDontSee(route('suppliers.create'));
            }
        }
        // A word that fits nobody does not mean that the list is empty.
        Supplier::create(['name' => 'Metal MMC']);
        $this->switchTo('director')->get(route('payments.create', ['q' => 'beton']))->assertOk()->assertSee('Heç kim tapılmadı.')->assertDontSee('siyahısı boşdur');
    }

    // Who sees what

    #[DataProvider('roles')]
    public function test_who_opens_the_pages_of_invoices(string $who, bool $sees, bool $writes): void
    {
        $invoice = $this->invoice([[$this->line('1', '1000'), '100', '10']]);
        $this->switchTo($who)->get(route('home'))->{$sees ? 'assertSee' : 'assertDontSee'}('Maliyyə');
        foreach ([route('invoices'), route('invoices.show', $invoice->id), route('payments'), route('expenses')] as $page) {
            $this->get($page)->assertStatus($sees ? 200 : 403);
        }
        foreach ([route('invoices.create'), route('payments.create'), route('expenses.create')] as $page) {
            $this->assertSame($writes, ! $this->get($page)->isForbidden());
        }
        foreach (['invoices.create' => $this->invoiceForm('10'), 'payments.create' => $this->paymentForm($this->account(), '10'), 'expenses.create' => $this->expenseForm('10')] as $route => $form) {
            $this->assertSame($writes, ! $this->post(route($route), $form)->isForbidden());
        }
        $this->assertSame($writes, ! $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'x'])->isForbidden());
        $this->assertSame($writes ? 'cancelled' : 'posted', $invoice->refresh()->status);
    }

    public static function roles(): array
    {
        return [
            'director' => ['director', true, true], 'finance' => ['finance', true, true], 'manager' => ['manager', true, false], 'buyer' => ['buyer', true, false],
            'admin' => ['admin', false, false], 'estimator' => ['estimator', false, false], 'foreman' => ['foreman', false, false], 'storekeeper' => ['storekeeper', false, false], 'customer' => ['customer', false, false], 'pricer' => ['pricer', false, false],
        ];
    }

    public function test_an_invoice_of_a_foreign_project_does_not_exist(): void
    {
        $other = $this->makeProject('Gizli');
        $other->members()->attach($this->people['finance']);
        $invoice = $this->invoice([[$this->line('1', '1000', project: $other), '100', '10']]);
        foreach (['manager', 'buyer'] as $who) {
            $this->switchTo($who)->get(route('invoices.show', $invoice->id))->assertNotFound();
            $this->get(route('files.show', $invoice->attachments()->sole()->id))->assertNotFound();
            $this->get(route('invoices'))->assertDontSee($invoice->number);
            $this->get(route('suppliers.show', $this->supplier->id))->assertDontSee($invoice->number)->assertDontSee('Gizli')->assertDontSee(azn('1000'));
        }
        // Finance writes only for its own projects.
        $mine = $this->invoice([], ['total' => '1'], post: false);
        $other->members()->detach($this->people['finance']);
        $this->switchTo('finance')->get(route('invoices.show', $invoice->id))->assertNotFound();
        $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'x'])->assertNotFound();
        $this->get(route('invoices.line', [$mine->id, $other->id]))->assertNotFound();
        $this->post(route('invoices.line', [$mine->id, $other->id]), ['movqe' => $other->estimates->first()->lines()->first()->id, 'quantity' => '1', 'price' => '1', 'form_key' => $this->key()])->assertNotFound();
    }

    public function test_a_line_of_another_project_cannot_be_put_under_this_one(): void
    {
        $foreign = $this->line('1', '1000', project: $this->secondProject());
        $invoice = $this->invoice([], ['total' => '1'], post: false);
        $this->post(route('invoices.line', [$invoice->id, $this->project->id]), ['movqe' => $foreign->ref(), 'quantity' => '1', 'price' => '1', 'form_key' => $this->key()])->assertNotFound();
        $this->assertSame(0, $invoice->lines()->count());
    }

    public function test_of_a_shared_invoice_a_person_sees_only_their_own_part(): void
    {
        $other = $this->makeProject('Gizli');
        $other->members()->attach($this->people['finance']);
        [$a, $b] = [$this->line('1', '1000'), $this->line('1', '1000', more: ['name' => 'Gizli material'], project: $other)];
        $invoice = $this->invoice([[$a, '10', '30'], [$b, '10', '70']], ['discount' => '100']);
        $page = $this->switchTo('buyer')->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('başqa layihələrin')->assertSee(azn('270'));
        foreach (['Gizli', azn('700'), azn('900'), azn('1000'), azn('630')] as $secret) {
            $page->assertDontSee($secret);
        }
        $this->get(route('invoices'))->assertSee(azn('270'))->assertDontSee('Gizli')->assertDontSee(azn('900'));
        $this->get(route('files.show', $invoice->attachments()->sole()->id))->assertNotFound();
        $this->switchTo('finance')->get(route('files.show', $invoice->attachments()->sole()->id))->assertOk();
        // Someone who does not see all of it cannot take all of it back.
        $other->members()->detach($this->people['finance']);
        $this->switchTo('finance')->get(route('invoices.show', $invoice->id))->assertOk()->assertDontSee('İnvoysu ləğv et');
        $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'x'])->assertNotFound();
        $this->assertSame('posted', $invoice->refresh()->status);
    }

    public function test_a_draft_is_seen_by_its_author_only(): void
    {
        $draft = $this->invoice([[$this->line('1', '1000'), '1', '10']], post: false);
        $this->get(route('invoices'))->assertSee($draft->number);
        $this->switchTo('director')->get(route('invoices.show', $draft->id))->assertNotFound();
        $this->get(route('invoices'))->assertDontSee($draft->number);
        $this->get(route('files.show', $draft->attachments()->sole()->id))->assertNotFound();
        $this->delete(route('invoices.drop', $draft->id))->assertNotFound();
        $this->post(route('invoices.save', $draft->id), ['action' => 'post'])->assertNotFound();
        $this->assertSame('draft', $draft->refresh()->status);
    }

    public function test_a_draft_closes_with_the_project_or_the_right_its_author_has_lost(): void
    {
        $other = $this->secondProject();
        $draft = $this->invoice([[$this->line('1', '1000', project: $other), '10', '13.57']], post: false);
        $closed = function () use ($draft): void {
            foreach ([route('invoices.show', $draft->id), route('invoices.edit', $draft->id), route('files.show', $draft->attachments()->sole()->id)] as $page) {
                $this->assertContains($this->get($page)->status(), [403, 404], $page);
            }
            $this->assertContains($this->postInvoice($draft)->status(), [403, 404]);
            $this->assertSame('draft', $draft->fresh()->status);
        };
        $other->members()->detach($this->people['finance']);
        $closed();
        $this->get(route('invoices'))->assertDontSee($draft->number);
        $other->members()->attach($this->people['finance']);
        $this->get(route('invoices.show', $draft->id))->assertOk()->assertSee('13,57');
        // From now on a manager without the right to prices.
        $this->people['finance']->setRoles([Role::Manager->value]);
        $this->switchTo($this->people['finance']->refresh());
        $closed();
        $this->get(route('invoices'))->assertOk()->assertDontSee($draft->number);
    }

    public function test_a_manager_without_the_right_to_costs_sees_no_sums(): void
    {
        $line = $this->line('1', '1000');
        $invoice = $this->invoice([[$line, '100', '13.57']]);
        $payment = $this->paid($bank = $this->account('Kapital', '7654.32'), '321.09');
        $expense = $this->spend('246.80', ['account_id' => $bank->id]);
        $pages = [route('invoices'), route('invoices.show', $invoice->id), route('payments'), route('payments.show', $payment->id), route('expenses'), route('expenses.show', $expense->id), route('suppliers.show', $this->supplier->id), route('projects.show', $this->project->id)];
        foreach ($pages as $page) {
            $html = $this->switchTo('manager')->get($page)->assertOk()->getContent();
            foreach (['13,57', azn('1357'), '321,09', azn('1035.91'), '246,80', azn('7654.32'), azn('7086.43')] as $secret) {
                $this->assertStringNotContainsString($secret, $html, $page);
            }
        }
        foreach ([route('cash'), route('cash.report'), route('cash.excel')] as $page) {
            $this->get($page)->assertForbidden();
        }
        $this->get(route('files.show', $invoice->attachments()->sole()->id))->assertNotFound();
        $this->assertSame(0, LogEntry::where('text', 'like', '%357%')->orWhere('text', 'like', '%321%')->orWhere('text', 'like', '%246%')->count());
        // With the right to costs the same person sees them.
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo($this->people['manager']->refresh())->get(route('invoices.show', $invoice->id))->assertSee(azn('1357'));
    }

    // Lists

    public function test_search_and_filters(): void
    {
        [$a, $b] = [$this->line('1', '1000'), $this->line('1', '1000', project: $other = $this->secondProject())];
        $late = $this->invoice([[$a, '10', '10']], ['number' => 'GEC-1', 'dated_on' => today()->subDays(40)->format('Y-m-d'), 'due_on' => today()->subDay()->format('Y-m-d')]);
        $today = $this->invoice([[$b, '10', '10']], ['number' => 'BU-GUN-2', 'due_on' => today()->format('Y-m-d')]);
        $paid = $this->invoice([[$a, '10', '10']], ['number' => 'ODENILIB-3', 'dated_on' => today()->subDays(40)->format('Y-m-d'), 'due_on' => today()->subDay()->format('Y-m-d')]);
        $this->paid($this->account(), '100', ["{$paid->id}-{$this->project->id}" => '100']);
        $seen = fn (array $query) => collect([$late, $today, $paid])->filter(fn (Invoice $invoice) => str_contains($this->get(route('invoices', $query))->getContent(), $invoice->number))->pluck('number')->all();
        $this->assertSame(['GEC-1', 'BU-GUN-2', 'ODENILIB-3'], $seen([]));
        $this->assertSame(['GEC-1', 'BU-GUN-2'], $seen(['hal' => 'borc']));
        $this->assertSame(['GEC-1'], $seen(['hal' => 'gecikir']));
        $this->assertSame(['BU-GUN-2'], $seen(['q' => $other->code]));
        $this->assertSame(['BU-GUN-2'], $seen(['q' => 'XƏSTƏXANA']));
        $this->assertSame(['GEC-1', 'ODENILIB-3'], $seen(['q' => 'metal '.today()->subDays(40)->format('d.m.Y')]));
        $this->assertSame(['ODENILIB-3'], $seen(['q' => 'odenilib']));
        $this->assertSame([], $seen(['q' => 'yoxdur']));
        $this->get(route('invoices.show', $late->id))->assertSee('Vaxtı keçib');
        $this->get(route('invoices.show', $today->id))->assertSee('Ödənilməyib');
    }

    public function test_a_closed_project_gets_no_new_invoice_but_its_debt_can_be_paid(): void
    {
        $line = $this->line('1', '1000');
        $invoice = $this->invoice([[$line, '10', '10']]);
        $draft = $this->invoice([[$line, '10', '10']], post: false);
        $this->project->update(['status' => 'closed']);
        $this->postInvoice($draft)->assertSessionHasErrors('project');
        $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'x'])->assertSessionHasErrors('project');
        $this->get(route('invoices.show', $invoice->id))->assertDontSee('İnvoysu ləğv et')->assertSee('Ödəniş yaz');
        $this->get(route('invoices.line', [$draft->id, $this->project->id]))->assertRedirect(route('projects.show', $this->project->id));
        $this->paid($this->account(), '100');
        $this->assertNumbers(['0'], [$this->debt()->debt()]);
    }

    /** The one who sees prices types what stands in the waybill, and that is dearer than it was ordered. */
    public function test_a_price_typed_at_the_receipt_is_not_called_the_price_of_the_order(): void
    {
        $item = $this->line('14', '500');
        $order = $this->ordered($item, '100', '10');
        $receipt = $this->bring($item, '100', '12');
        $this->assertSame(['received', $order->lines->sole()->id, '12.0000'], [$order->fresh()->status, $receipt->lines->sole()->order_line_id, $receipt->lines->sole()->price]);
        $invoice = $this->invoice([[$item, '100', '10']]);
        $this->get(route('invoices.show', $invoice->id))->assertSee('qəbulda qiymət: 12,00')->assertDontSee('sifarişdə qiymət: 12,00');
    }
}
