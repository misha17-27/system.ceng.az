<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineLabour;
use App\Models\LogEntry;
use App\Models\MontageAnswer;
use App\Models\Notice;
use App\Models\ReceiptLine;
use App\Support\Labour\Accruing;
use App\Support\Labour\Mounting;
use App\Support\Money\Billing;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** Installation that a supplier has sold together with his goods: as a line of its own or inside their price, and the master who is paid for the same work. */
class MontageTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private EstimateLine $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->line = $this->line('14', '500');
    }

    /** A hundred ordered for nine, all of it here and on the site. */
    private function delivered(string $price = '9'): void
    {
        $this->receive($this->ordered($this->line, '100', $price), '100');
        $this->move($this->line, 'ver', '100')->assertSessionHasNoErrors();
    }

    /**
     * A day of work: so much was done, and as much material went into it.
     *
     * @param  array<int, string>  $volumes  who has done how much of it, by the number of the terms
     */
    private function worked(string $quantity, array $volumes = [], int $daysAgo = 0): void
    {
        $this->approve($this->reported([[$this->line, $quantity, ...$volumes ? [$volumes] : []]], [[$this->line, $quantity]], $daysAgo))->assertSessionHasNoErrors();
    }

    /** Material, expenses, wages and installation. */
    private function cost(): string
    {
        $sums = new Sums([$this->project->id]);
        [$money, $wages] = [new ProjectMoney($this->project, $sums), $sums->wages()->of($this->project->id)];

        return (string) $money->used()->plus($money->expenses)->plus($wages->accrued)->plus($wages->montage);
    }

    /** 900 for a hundred with their installation, in one price or in two lines. @return InvoiceLine where the installation is */
    private function billed(bool $isOnePrice): InvoiceLine
    {
        if ($isOnePrice) {
            $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
            $this->divide($row, '300', '100')->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', $row->invoice_id));

            return $row;
        }
        $invoice = $this->invoice([[$this->line, '100', '6']], ['total' => '900'], post: false);
        $row = $this->addMontage($invoice, $this->line, '100', '3');
        $this->postInvoice($invoice)->assertSessionHasNoErrors();

        return $row;
    }

    /** The example of the task, both ways of writing it. What was agreed in the order does not matter any more, whether it is the same price or another one. */
    public function test_an_order_at_nine_and_an_invoice_with_installation(): void
    {
        foreach ([8 => [false, '9.5'], 6 => [true, '9.5'], 4 => [false, '9'], 2 => [true, '9']] as $day => [$isOnePrice, $price]) {
            $this->line = $this->line("15.{$day}", '500');
            $before = [$this->cost(), (string) $this->debt()->debt()];
            $more = fn (string $now, string $was) => (string) decimal($now)->minus($was)->toScale(2);
            $this->delivered($price);
            $this->worked('60', daysAgo: $day);
            $this->billed($isOnePrice);
            // 60 × 6 and the 300 of the installation.
            $this->assertSame('660.00', $more($this->cost(), $before[0]));
            $this->worked('40', daysAgo: $day - 1);
            $this->assertSame(['900.00', '900.00'], [$more($this->cost(), $before[0]), $more($this->debt()->debt(), $before[1])]);
        }
    }

    /** 300 to a master for the same work: 1 200, until somebody has said that it is the same. */
    public function test_a_master_who_is_paid_for_the_same_work(): void
    {
        $this->delivered();
        $deal = $this->deal('Elşən', 'volume', '3', $this->line, ['starts_on' => '2026-12-20']);
        $this->worked('60', [$deal->id => '60'], daysAgo: 1);
        $this->worked('40', [$deal->id => '40']);
        $row = $this->billed(true);
        $sums = fn () => [$this->cost(), (string) $this->wages()->of($this->project->id)->twice, $this->owed($deal)[2]];
        $this->assertSame(['1200.00', '300.00', '300.00'], $sums());
        $this->sameWork($deal, $row, 'same')->assertSessionHasNoErrors()->assertRedirect(route('deals.show', $deal->id).'#montaj');
        $this->assertSame(['900.00', '0.00', '0.00'], $sums());
        // Whoever answers something else later is right, too.
        $this->sameWork($deal, $row, 'other')->assertSessionHasNoErrors();
        $this->assertSame(['1200.00', '0.00', '300.00'], $sums());
        $this->sameWork($deal, $row, 'same')->assertSessionHasNoErrors();
        $this->assertSame(['same', 'other', 'same'], MontageAnswer::orderBy('id')->pluck('answer')->all());
        // Without the invoice his work counts again, and so does the price of the order.
        $this->switchTo('finance')->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame(['1200.00', '0.00', '300.00'], $sums());
    }

    /** He has earned 500, and 300 of it are in the invoice already. */
    public function test_only_what_is_above_the_invoice_is_owed_to_him(): void
    {
        $this->delivered();
        $deal = $this->deal('Elşən', 'volume', '5', $this->line);
        $this->worked('100', [$deal->id => '100']);
        $this->sameWork($deal, $this->billed(false), 'same')->assertSessionHasNoErrors();
        $this->assertSame([['500.00', '0.00', '200.00', '0.00'], '1100.00'], [$this->owed($deal), $this->cost()]);
    }

    /** 900 for a hundred and nobody knows how much of it is installation: what the master has earned waits. */
    public function test_a_package_that_nobody_has_divided(): void
    {
        $this->delivered();
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $this->worked('100', [$deal->id => '100']);
        $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
        $this->divide($row, null)->assertSessionHasNoErrors();
        $sums = fn () => [$this->cost(), $this->owed($deal)[2], $this->wages()->of($this->project->id)->isPart];
        $this->assertSame(['900.00', '0.00', true], $sums());
        // Divided: both count, and somebody is asked.
        $this->divide($row, '300', '100')->assertSessionHasNoErrors();
        $this->assertSame(['1200.00', '300.00', false], $sums());
        // Or somebody says that he does another part of it.
        $second = $this->invoice([[$this->line, '10', '9']])->lines()->sole();
        $this->divide($second, null)->assertSessionHasNoErrors();
        $this->assertSame(['0.00', true], array_slice($sums(), 1));
        $this->sameWork($deal, $second, 'shared')->assertSessionHasNoErrors();
        $this->assertSame(['300.00', false], array_slice($sums(), 1));
    }

    /** Ten of the hundred are given back. If the installation was in their price, the supplier takes that off, too: 810 are owed, and 540 for the goods and 270 for the installation are 810. */
    public function test_goods_that_go_back_take_their_installation_with_them(): void
    {
        $cost = fn () => (string) $this->stock($this->line)->value()->plus($this->wages()->of($this->project->id)->montage);
        foreach ([[true, '810.00', '270.00'], [false, '840.00', '300.00']] as $index => [$isOnePrice, $owed, $montage]) {
            $this->line = $this->line((string) (20 + $index), '500');
            $receipt = $this->receive($this->ordered($this->line, '100', '9'), '100');
            $row = $this->billed($isOnePrice);
            $this->move($this->line, 'techizatciya', '10', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
            $this->assertSame([$owed, $owed, $montage], [(string) $this->debt()->debt(), $cost(), (string) $this->wages()->montage[$row->id]->amount]);
            $this->switchTo('finance')->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        }
    }

    /** 500 were accepted, and the supplier has installed a hundred of them. */
    public function test_they_share_the_work(): void
    {
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $this->accepted($this->line, '500');
        $row = $this->billed(true);
        $this->sameWork($deal, $row, 'shared')->assertSessionHasNoErrors();
        $this->assertSame('400', qty(Accruing::room($deal->refresh(), $this->wages())->free));
        $this->sameWork($deal, $row, 'other')->assertSessionHasNoErrors();
        $this->assertSame('500', qty(Accruing::room($deal->refresh(), $this->wages())->free));
    }

    // A line of its own

    /** Nothing of it ever comes or goes back, so it is not compared with what has come, it does not say that the goods have their invoice, and it gives them no price. */
    public function test_installation_is_no_goods(): void
    {
        $this->receive($this->ordered($this->line, '100', '9'), '100');
        $invoice = $this->invoice([], ['total' => '300'], post: false);
        $this->addMontage($invoice, $this->line, '100', '3');
        $this->assertStringContainsString('Hələ material yoxdur', $this->said($this->get(route('invoices.show', $this->invoice([], ['total' => '1'], post: false)->id))));
        $draft = $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Material və montaj')->assertSee('Material və montajın cəmi')->assertSee('Gəlib, amma invoysu yoxdur')->assertDontSee('Bu təchizatçı üzrə')->assertDontSee('qiymət: 9,00');
        $this->assertStringContainsString('Montaj', $this->said($draft));
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('qəbul edilməyib', $this->said($this->get(route('invoices.show', $invoice->id))->assertOk()->assertDontSee('Bu təchizatçı üzrə')));
        $this->assertSame([], app(Billing::class)->compare($invoice));
        $offered = fn () => app(Billing::class)->unbilled($this->invoice([], ['total' => '1'], post: false), [$this->project->id])->map(fn (ReceiptLine $line) => qty($line->left))->all();
        $this->assertSame(['100'], $offered());
        $this->assertNumbers(['900'], [$this->stock($this->line)->value()]);
        $this->assertSame('300.00', (string) $this->debt()->debt());
        // Whatever goes back is not in any invoice yet, so nothing is taken off for it.
        $this->move($this->line, 'techizatciya', '40', ['receipt_line_id' => ReceiptLine::sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();
        $this->assertSame([['60'], '300.00', '300.00'], [$offered(), (string) $this->debt()->debt(), (string) $this->wages()->of($this->project->id)->montage]);
    }

    /** 900 less 90 and 30 for the way: each line has its share of both, and the cost knows neither of them. */
    public function test_discount_and_delivery_are_shared_with_the_installation(): void
    {
        $this->delivered();
        $invoice = $this->invoice([[$this->line, '100', '6']], ['total' => '840', 'discount' => '90', 'delivery' => '30'], post: false);
        $this->addMontage($invoice, $this->line, '100', '3');
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertSame([['60.00', '20.00'], ['30.00', '10.00']], $invoice->lines()->orderBy('id')->get()->map(fn (InvoiceLine $line) => [$line->discount, $line->delivery])->all());
        $this->worked('100');
        $this->assertSame(['840.00', '900.00'], [(string) $this->debt()->debt(), decimal($this->cost())->toScale(2)->__toString()]);
    }

    /** First the project, if there is more than one, then the work, and then how much of it. */
    public function test_a_line_of_installation_is_written_step_by_step(): void
    {
        $door = $this->line('15', '40', more: ['name' => 'Qapı', 'unit' => 'ədəd']);
        $invoice = $this->invoice([[$this->line, '100', '6']], ['total' => '900'], post: false);
        // What was typed in the draft is kept on the way.
        $row = $invoice->lines()->sole();
        $this->post(route('invoices.save', $invoice->id), ['action' => 'montage', 'lines' => [$row->id => ['quantity' => '100', 'price' => '6,5']]])->assertRedirect(route('invoices.montage', $invoice->id));
        $this->assertSame('6.5000', $row->refresh()->price);
        $this->get(route('invoices.montage', $invoice->id))->assertRedirect($pick = route('invoices.montage', [$invoice->id, $this->project->id]));
        $this->get($pick)->assertOk()->assertSee('Nə quraşdırılıb?')->assertSee("{$pick}?movqe={$door->ref()}", false);
        $this->get("{$pick}?movqe={$door->ref()}")->assertOk()->assertSee('Qapı')->assertSee('Quraşdırılan həcm, ədəd');
        $wrong = $this->from("{$pick}?movqe={$door->ref()}")->followingRedirects()->post($pick, ['movqe' => $door->ref(), 'quantity' => 'on', 'price' => '', 'form_key' => $this->key()])->assertOk()->assertSee('value="on"', false);
        $this->assertStringContainsString('Rəqəm yazın. Məsələn: 12,5', $this->said($wrong));
        $this->assertSame(1, $invoice->lines()->count());
        $form = ['movqe' => $door->ref(), 'quantity' => '10', 'price' => '25', 'form_key' => $this->key()];
        $this->post($pick, $form)->assertSessionHas('success', 'Montaj əlavə edildi.');
        // The button once more, or "back" and then the button.
        $this->post($pick, $form)->assertRedirect(route('invoices.show', $invoice->id))->assertSessionHas('warning');
        $this->assertSame([[$door->id, '10.0000', '25.0000', true]], $invoice->lines()->where('is_labour', true)->get()->map(fn (InvoiceLine $line) => [$line->estimate_line_id, $line->quantity, $line->price, $line->is_labour])->all());

        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach(array_column($this->people, 'id'));
        $this->get(route('invoices.montage', $invoice->id))->assertOk()->assertSee('Montaj hansı layihə üçündür?')->assertSee('Körpü');
        // A work of the other project is not in this one.
        $this->get(route('invoices.montage', [$invoice->id, $bridge->id, 'movqe' => $door->ref()]))->assertNotFound();
        $this->post(route('invoices.montage', [$invoice->id, $bridge->id]), [...$form, 'form_key' => $this->key()])->assertNotFound();
        // A posted invoice takes no more lines.
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->post($pick, [...$form, 'form_key' => $this->key()])->assertRedirect(route('invoices.show', $invoice->id))->assertSessionHas('warning', Invoice::FIXED);
        $this->assertSame(2, $invoice->lines()->count());
    }

    // One price for goods with their installation

    /** From the line in the draft, and what is typed there is not lost. */
    public function test_a_price_is_divided_in_a_draft(): void
    {
        $invoice = $this->invoice([[$this->line, '100', '9']], ['total' => '1000'], post: false);
        $row = $invoice->lines()->sole();
        $save = fn (string $quantity, string $price) => $this->switchTo('finance')->from(route('invoices.show', $invoice->id))->post(route('invoices.save', $invoice->id), ['action' => "split-{$row->id}", 'lines' => [$row->id => ['quantity' => $quantity, 'price' => $price]]]);
        $save('100', '')->assertRedirect(route('invoices.show', $invoice->id))->assertSessionHasErrors(["lines.{$row->id}.price" => 'Əvvəl qiyməti yazın.']);
        $save('', '10')->assertSessionHasErrors(["lines.{$row->id}.quantity" => 'Əvvəl miqdarı yazın.']);
        $save('100', '10')->assertRedirect($url = route('invoices.split', [$invoice->id, $row->id]));
        $this->assertStringContainsString('100 m² × 10,00 = 1 000,00 AZN', $this->said($this->get($url)->assertOk()));
        $this->divide($row, '300', '100')->assertSessionHasNoErrors()->assertSessionHas('success', 'Yazıldı: material 700,00 AZN, montaj 300,00 AZN.');
        $this->assertStringContainsString('Qiymətə montaj da daxildir: 100 m². Montaj 300,00 AZN, material 700,00 AZN', $this->said($this->get(route('invoices.show', $invoice->id))));
        // A draft is only his own: nobody has read it yet, so he changes it without a reason, and the journal says nothing of it.
        $this->divide($row, '250')->assertSessionHasNoErrors();
        $this->assertSame([2, 0], [InvoiceLineLabour::count(), LogEntry::where('text', 'like', '%montaj%')->count()]);
        // The price is corrected afterwards, and then the installation is more than all of it.
        $page = $this->from(route('invoices.show', $invoice->id))->followingRedirects()->post(route('invoices.save', $invoice->id), ['action' => 'post', 'lines' => [$row->id => ['quantity' => '100', 'price' => '2,5']]]);
        $this->assertStringContainsString('Bu qiymətdə 250,00 AZN montaj yazılıb, sətrin məbləği isə 250,00 AZN-dir. Qiyməti və ya montajı düzəldin.', $this->said($page));
        $this->assertSame(['draft', 'draft'], [$invoice->refresh()->status, $row->invoice->refresh()->status]);
        $this->post(route('invoices.save', $invoice->id), ['action' => 'keep', 'lines' => [$row->id => ['quantity' => '100', 'price' => '2,5']]])->assertSessionHasNoErrors();
        $this->assertStringContainsString('montaj sətrin məbləğindən az olmalıdır', $this->said($this->get(route('invoices.show', $invoice->id))));
        $this->post(route('invoices.save', $invoice->id), ['action' => 'keep', 'lines' => [$row->id => ['quantity' => '100', 'price' => '']]])->assertSessionHasNoErrors();
        $this->get(route('invoices.show', $invoice->id))->assertOk()->assertSee('Montaj 250,00');
        // "Montaj yoxdur" asks for no reason here either.
        $this->post(route('invoices.save', $invoice->id), ['action' => 'keep', 'lines' => [$row->id => ['quantity' => '100', 'price' => '10']]])->assertSessionHasNoErrors();
        $this->post(route('invoices.unsplit', [$invoice->id, $row->id]), ['version' => $this->versionOf($url)])->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', $invoice->id));
        $this->get(route('invoices.show', $invoice->id))->assertDontSee('Montaj 250,00');
        // Every line that is wrong is named at once.
        $two = $this->invoice([[$this->line, '10', '9'], [$this->line('15', '40'), '10', '9']], post: false);
        $prices = [];
        foreach ($two->lines()->get() as $line) {
            $this->divide($line, '50')->assertSessionHasNoErrors();
            $prices[$line->id] = ['quantity' => '10', 'price' => '4'];
        }
        $this->post(route('invoices.save', $two->id), ['action' => 'post', 'lines' => $prices])->assertSessionHasErrors(array_map(fn (int $id) => "lines.{$id}.price", array_keys($prices)));
        // The form of a draft has no field for a reason. Whoever sends one all the same changes the draft, and that is all.
        foreach ($two->lines()->get() as $line) {
            $this->divide($line, '40', more: ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        }
        $this->get(route('invoices.show', $two->id))->assertOk()->assertSee('Montaj 40,00')->assertDontSee('Səhv');
        $this->assertSame(0, InvoiceLineLabour::whereNotNull('reason')->count());
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        $this->assertSame('0.00', (string) $this->wages()->of($this->project->id)->montage);
    }

    /** Whoever changes what others have read already says why. Whoever writes what nobody knew does not have to. */
    public function test_a_posted_price_is_divided_and_what_was_known_changes_only_with_a_reason(): void
    {
        $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
        $entries = fn () => LogEntry::where('text', 'like', '%montaj%')->orderBy('id')->pluck('text')->all();
        $link = fn () => preg_match('#/bol/\d+">([^<]*)</a>#', $this->get(route('invoices.show', $row->invoice_id))->assertOk()->getContent(), $found) ? $found[1] : null;
        $this->assertSame('Paketi böl', $link());
        $this->divide($row, null)->assertSessionHasNoErrors();
        $this->assertSame('Paketi böl', $link());
        $this->divide($row, '300')->assertSessionHasNoErrors();
        $this->assertSame('Montajı dəyiş', $link());
        $this->divide($row, '300', '100')->assertSessionHasNoErrors();
        $this->assertSame([3, 3], [InvoiceLineLabour::count(), count($entries())]);
        foreach ([['250', '100'], ['300', '90'], ['300', null], [null, '100']] as [$amount, $quantity]) {
            $this->divide($row, $amount, $quantity)->assertSessionHasErrors(['reason' => 'Əvvəl yazılanı dəyişirsiniz. Səbəbini yazın.']);
        }
        $this->assertSame(3, InvoiceLineLabour::count());
        $this->divide($row, '250', '100', ['reason' => 'Akt üzrə 250'])->assertSessionHasNoErrors();
        $this->assertSame('İnvoys № A-1, Dam örtüyü: qiymətin montaj hissəsi dəyişdirildi', str_replace($row->invoice->title(), 'İnvoys № A-1', $entries()[3]));
        // Prices are not for everybody who reads the journal, and a reason usually says one. It stands next to the sums, for whoever sees them.
        $this->assertSame([], preg_grep('/250|300|900|Akt/', $entries()));
        $why = fn (string $who) => $this->said($this->switchTo($who)->get(route('invoices.show', $row->invoice_id))->assertOk());
        $signed = $this->people['finance']->full_name.', '.now()->format('d.m.Y');
        foreach (['finance', 'buyer', 'director'] as $who) {
            $this->assertStringContainsString("Montaj 250,00 AZN, material 650,00 AZN Dəyişdirdi: {$signed}. Əvvəl: montaj 300,00 AZN. Səbəb: Akt üzrə 250", $why($who));
        }
        $this->assertStringContainsString('Qiymətə montaj da daxildir', $why('manager'));
        $this->assertStringNotContainsString('Səbəb', $why('manager'));
        $this->switchTo('finance');
        // The same again writes nothing.
        $this->divide($row, '250,00', '100')->assertSessionHasNoErrors();
        $this->assertSame(4, InvoiceLineLabour::count());
        $unsplit = fn (array $form) => $this->from($url = route('invoices.split', [$row->invoice_id, $row->id]))->post(route('invoices.unsplit', [$row->invoice_id, $row->id]), ['version' => $this->versionOf($url), ...$form]);
        $unsplit([])->assertRedirect(route('invoices.split', [$row->invoice_id, $row->id]).'#yoxdur')->assertSessionHasErrors(['reason' => 'Səbəbi yazın.'], null, 'yoxdur');
        $unsplit(['reason' => 'Səhvən yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame([5, '0.00'], [InvoiceLineLabour::count(), InvoiceLineLabour::orderByDesc('id')->value('amount')]);
        $unsplit(['reason' => 'Səhvən yazılıb'])->assertSessionHasNoErrors();
        $this->assertSame([5, 5], [InvoiceLineLabour::count(), count($entries())]);
        $this->get(route('invoices.show', $row->invoice_id))->assertOk()->assertSee('Paketi böl')->assertDontSee('Qiymətə montaj da daxildir');
        $this->assertStringContainsString("Qiymətdə montaj yoxdur. Dəyişdirdi: {$signed}. Əvvəl: montaj 250,00 AZN, 100 m². Səbəb: Səhvən yazılıb", $why('finance'));
        $this->assertStringNotContainsString('montaj yoxdur', $why('manager'));
        $this->switchTo('finance');
        $this->divide($row, '200', '100', ['reason' => 'Yenə var.'])->assertSessionHasNoErrors();
        $this->assertStringContainsString("material 700,00 AZN Dəyişdirdi: {$signed}. Əvvəl: montaj yoxdur. Səbəb: Yenə var. ", $why('finance'));
        // The invoice itself, its debt and its paper are what they were.
        $this->assertSame(['900.00', '900.00', 1], [(string) $this->debt()->debt(), $row->invoice->refresh()->total, $row->invoice->attachments()->count()]);
    }

    /** The installation is less than the price, and what somebody has typed stays in its field. */
    public function test_mistakes_stand_at_their_fields(): void
    {
        $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
        $less = 'Montaj sətrin məbləğindən (900,00 AZN) az olmalıdır: qalanı materialın öz qiymətidir.';
        foreach ([['900', $less], ['900,01', $less], ['üç yüz', 'Rəqəm yazın. Məsələn: 12,5'], ['-5', null], ['1,234', null]] as [$amount, $text]) {
            $page = $this->divide($row, $amount, '40')->assertSessionHasErrors($text === null ? 'amount' : ['amount' => $text]);
            $this->get($page->headers->get('Location'))->assertOk()->assertSee("value=\"{$amount}\"", false)->assertSee('value="40"', false);
        }
        $this->divide($row, '899,99', '0')->assertSessionHasErrors('quantity');
        $this->assertSame(0, InvoiceLineLabour::count());
        $this->divide($row, '899,99')->assertSessionHasNoErrors();
        $this->assertSame('899.99', InvoiceLineLabour::sole()->amount);
    }

    /** While the sum is not known, whatever is added is news. But what somebody has written about the volume or the work is not changed in silence. */
    public function test_what_was_written_before_the_sum_was_known(): void
    {
        $hang = $this->line('16', '500', more: ['name' => 'Panellərin quraşdırılması', 'kind' => 'work']);
        $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
        $url = route('invoices.split', [$row->invoice_id, $row->id]);
        $this->divide($row, null)->assertSessionHasNoErrors();
        $this->divide($row, null, '100')->assertSessionHasNoErrors();
        $this->divide($row, null, '100', ['movqe' => $hang->ref()])->assertSessionHasNoErrors();
        $this->get($url)->assertOk()->assertDontSee('Niyə dəyişir?');
        foreach ([['80', $hang], [null, $hang], ['100', $this->line]] as [$quantity, $work]) {
            $this->divide($row, '300', $quantity, ['movqe' => $work->ref()])->assertSessionHasErrors(['reason' => 'Əvvəl yazılanı dəyişirsiniz. Səbəbini yazın.']);
        }
        // Then the page asks for it, and keeps what was typed.
        $form = ['amount' => '300', 'quantity' => '80', 'version' => $this->versionOf($url), 'form_key' => $this->key()];
        $page = $this->from($url)->followingRedirects()->post($url, $form);
        $this->assertStringContainsString('Niyə dəyişir? Əvvəl yazılanı dəyişirsinizsə, səbəbini yazın. Əvvəl yazılanı dəyişirsiniz. Səbəbini yazın.', $this->said($page->assertOk()->assertSee('value="80"', false)->assertSee('value="300"', false)));
        $this->assertSame(3, InvoiceLineLabour::count());
        $this->divide($row, '300', '100')->assertSessionHasNoErrors();
        $this->divide($row, '300', '80', ['reason' => 'Akt üzrə 80'])->assertSessionHasNoErrors();
        $this->assertSame([$hang->id, '80.0000', 'Akt üzrə 80'], array_values(InvoiceLineLabour::orderByDesc('id')->first()->only(['estimate_line_id', 'quantity', 'reason'])));
        // The page of the invoice says what is different now, and nothing else, of every line that was changed.
        $page = fn () => $this->said($this->switchTo('finance')->get(route('invoices.show', $row->invoice_id))->assertOk());
        $this->assertStringContainsString('. Əvvəl: 100 m². Səbəb: Akt üzrə 80', $page());
        $this->divide($row, '300', '80', ['movqe' => $this->line->ref(), 'reason' => 'Paneli usta asıb'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('. Əvvəl: B01-016 Panellərin quraşdırılması. Səbəb: Paneli usta asıb', $page());
    }

    /** A colleague has divided it meanwhile. The page from before does not write over that, and says so once. */
    public function test_a_page_from_before_writes_nothing_over(): void
    {
        $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
        $url = route('invoices.split', [$row->invoice_id, $row->id]);
        $old = ['quantity' => '100', 'version' => $this->switchTo('finance')->versionOf($url), 'form_key' => $this->key()];
        $this->divide($row, '300', who: 'director')->assertSessionHasNoErrors();
        $page = $this->switchTo('finance')->from($url)->followingRedirects()->post($url, [...$old, 'amount' => '200']);
        $this->assertStringContainsString('Siz yazarkən bu sətir dəyişib. Aşağıda yoxlayın və yenidən saxlayın.', $this->said($page->assertOk()->assertSee('value="200"', false)));
        $this->from($url)->post(route('invoices.unsplit', [$row->invoice_id, $row->id]), ['reason' => 'x', 'version' => $old['version']])->assertSessionHasErrors('project');
        $this->assertSame(['300.00'], InvoiceLineLabour::pluck('amount')->all());
        // The same button twice, or "back" in the browser and once more: nothing happens, and nobody is blamed.
        $form = ['amount' => '200', 'quantity' => '100', 'reason' => 'Akt üzrə', 'version' => $this->versionOf($url), 'form_key' => $this->key()];
        foreach (range(1, 3) as $press) {
            $this->from($url)->post($url, $form)->assertSessionHasNoErrors()->assertRedirect(route('invoices.show', $row->invoice_id))->assertSessionHas('success');
        }
        $this->assertSame(['300.00', '200.00'], InvoiceLineLabour::orderBy('id')->pluck('amount')->all());
        // Taken back and written once more with the same button: that is a new word, not the old one.
        $this->post(route('invoices.unsplit', [$row->invoice_id, $row->id]), ['reason' => 'Səhv', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->from($url)->post($url, $form)->assertSessionHasErrors('project');
        $this->divide($row, '200', '100', ['reason' => 'Yenə var'])->assertSessionHasNoErrors();
        $this->assertSame(['300.00', '200.00', '0.00', '200.00'], InvoiceLineLabour::orderBy('id')->pluck('amount')->all());
    }

    /** The doors are goods, and to hang them is another line of the estimate. Material outside the estimate has no line at all, so it is chosen. */
    public function test_which_work_it_is(): void
    {
        [$door, $hang] = [$this->line('15', '40', more: ['name' => 'Qapı', 'unit' => 'ədəd']), $this->line('16', '40', more: ['name' => 'Qapıların quraşdırılması', 'unit' => 'dəst', 'kind' => 'work'])];
        [$goods, $work] = [$this->deal('Elşən', 'volume', '20', $door), $this->deal('Rauf', 'volume', '30', $hang)];
        $row = $this->invoice([[$door, '10', '300']])->lines()->sole();
        $url = route('invoices.split', [$row->invoice_id, $row->id]);
        $this->switchTo('finance')->get("{$url}?is=sec")->assertOk()->assertSee('Nə quraşdırılıb?')->assertSee("{$url}?movqe={$hang->ref()}", false)->assertSee('name="is" value="sec"', false);
        $this->get("{$url}?movqe={$hang->ref()}")->assertOk()->assertSee('Nə qədər quraşdırılıb, dəst')->assertSee('name="movqe" value="'.$hang->ref().'"', false);
        $this->divide($row, '500', '10', ['movqe' => $hang->ref()])->assertSessionHasNoErrors();
        $asked = fn () => array_keys($this->wages()->asked);
        $this->assertSame(["{$work->id}.{$row->id}"], $asked());
        $this->assertStringContainsString('Qiymətə montaj da daxildir: B01-016 Qapıların quraşdırılması, 10 dəst. Montaj 500,00 AZN', $this->said($this->get(route('invoices.show', $row->invoice_id))));
        $this->get($url)->assertSee('Qapıların quraşdırılması');
        // It was the line of the doors after all: the other master is asked about, and the answer about the first one is of no use now.
        $this->sameWork($work, $row, 'same')->assertSessionHasNoErrors();
        $this->divide($row, '500', '10', ['movqe' => $door->ref(), 'reason' => 'Başqa mövqe'])->assertSessionHasNoErrors();
        $this->assertSame(["{$goods->id}.{$row->id}"], $asked());
        $this->assertNull(InvoiceLineLabour::orderByDesc('id')->first()->estimate_line_id);
        $this->sameWork($work, $row, 'other')->assertSessionHasErrors(['project' => 'Bu montaj daha bu razılaşmaya aid deyil: invoys ləğv edilib və ya dəyişdirilib.']);

        $extra = $this->invoice([], ['total' => '80'], post: false);
        $this->post(route('invoices.line', [$extra->id, $this->project->id]), ['esas' => 'yox', 'name' => 'Pilləkən', 'unit' => 'dəst', 'quantity' => '4', 'price' => '20', 'site_id' => $door->site_id, 'extra_reason' => 'Lazımdır', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postInvoice($extra)->assertSessionHasNoErrors();
        $stairs = $extra->lines()->sole();
        $this->switchTo('finance')->get(route('invoices.split', [$extra->id, $stairs->id]))->assertOk()->assertSee('Smetada yoxdur')->assertSee('Smetadan seç');
        $this->divide($stairs, '30', '4')->assertSessionHasNoErrors();
        $this->assertSame([["{$goods->id}.{$row->id}"], '530.00'], [$asked(), (string) $this->wages()->of($this->project->id)->montage]);
        $this->divide($stairs, '30', '4', ['movqe' => $hang->ref(), 'reason' => 'Mövqe tapıldı'])->assertSessionHasNoErrors();
        $this->assertSame(["{$goods->id}.{$row->id}", "{$work->id}.{$stairs->id}"], $asked());
        // Only a line of the estimate can be installed.
        $this->divide($stairs, '30', '4', ['movqe' => $stairs->ref()])->assertNotFound();
    }

    // "Eyni işdir?"

    /** Whichever comes second, the terms or the invoice, somebody is asked, and from that moment both know what the other says. */
    public function test_it_is_asked_in_every_order(): void
    {
        $asked = fn () => array_keys($this->wages()->asked);
        // The invoice first.
        $row = $this->billed(true);
        $this->assertSame([], $asked());
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $this->assertSame([$first = "{$deal->id}.{$row->id}"], $asked());
        // The terms first.
        $second = $this->billed(false);
        $this->assertSame([$first, $next = "{$deal->id}.{$second->id}"], $asked());
        $this->sameWork($deal, $row, 'same')->assertSessionHasNoErrors();
        $this->sameWork($deal, $second, 'other')->assertSessionHasNoErrors();
        $this->assertSame([[], [$first => 'same', $next => 'other']], [$asked(), $this->wages()->met]);
        // He is paid by volume, and another one for all of it: each is asked about.
        $other = $this->deal('Rauf', 'fixed', '900', $this->line);
        $this->assertSame(["{$other->id}.{$row->id}", "{$other->id}.{$second->id}"], $asked());
        // Another sum in the same invoice is the same work, so the answer stays.
        $this->divide($row, '200', '100', ['reason' => 'Dəqiqləşdi'])->assertSessionHasNoErrors();
        $this->assertSame('same', $this->wages()->met[$first]);
        // Without installation there is nothing to ask, and if it is written again, the last answer counts.
        $this->switchTo('finance')->post(route('invoices.unsplit', [$row->invoice_id, $row->id]), ['reason' => 'Səhv', 'version' => $this->versionOf(route('invoices.split', [$row->invoice_id, $row->id]))])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey($first, $this->wages()->met);
        $this->divide($row, '200', '100', ['reason' => 'Yenə var'])->assertSessionHasNoErrors();
        $this->assertSame('same', $this->wages()->met[$first]);
        // With the invoice its answers go, and that of a new one is asked for again.
        $this->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertArrayNotHasKey($first, $this->wages()->met);
        $new = $this->billed(true);
        $this->assertContains("{$deal->id}.{$new->id}", $asked());
    }

    /** Most invoices are for goods alone, and what masters are owed does not follow from them. In five years it takes most of a second to count that, and in every project of the invoice. */
    public function test_an_invoice_for_goods_does_not_count_the_masters(): void
    {
        $this->deal('Elşən', 'volume', '8', $this->line, ['starts_on' => '2026-12-14']);
        $asked = 0;
        DB::listen(function (QueryExecuted $query) use (&$asked): void {
            $asked += (int) str_contains($query->sql, 'as rates');
        });
        $times = function (callable $work) use (&$asked): int {
            $asked = 0;
            $work();

            return $asked;
        };
        $cancel = fn (InvoiceLine $row) => $this->switchTo('finance')->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $goods = $this->invoice([[$this->line, '10', '9']], post: false)->lines()->sole();
        $this->assertSame([0, 0], [$times(fn () => $this->postInvoice($goods->invoice)->assertSessionHasNoErrors()), $times(fn () => $cancel($goods))]);
        // Installation in the price or beside it is asked about at once, and no more when the invoice is gone.
        foreach ([true, false] as $isOnePrice) {
            $row = $this->billed($isOnePrice);
            $told = fn () => Notice::where('type', 'montage')->count();
            $this->assertSame([1, 1], [$told(), min(1, $times(fn () => $cancel($row)))]);
            $this->assertSame(0, $told());
        }
    }

    /** The list of what waits takes the terms out of the database, and the sums count them: both have to mean the same ones, whatever has been written about the installation and whoever has answered. */
    public function test_the_list_and_the_sums_ask_about_the_same_terms(): void
    {
        $other = $this->line('15', '500');
        $deals = [$this->deal('Elşən', 'volume', '3', $this->line), $this->deal('Rauf', 'fixed', '900', $this->line), $this->deal('Tural', 'volume', '4', $other), $this->deal('Vaqif', 'day', '35'), $this->deal('Kərim', 'fixed', '500', $other)];
        // The project was closed before his first day.
        $deals[4]->forceFill(['starts_on' => '2026-12-30', 'ends_on' => '2026-12-29'])->save();
        $rows = [];
        foreach (range(1, 6) as $number) {
            $invoice = $this->invoice([[$number % 2 ? $this->line : $other, '10', '9']], ['total' => $number > 4 ? '120' : '90'], post: false);
            $rows[] = $invoice->lines()->sole();
            if ($number > 4) {
                $rows[] = $this->addMontage($invoice, $this->line, '10', '3');
            }
            $number === 6 ?: $this->postInvoice($invoice)->assertSessionHasNoErrors();
        }
        mt_srand(20261228);
        $any = fn (array $all) => $all[mt_rand(0, count($all) - 1)];
        $seen = [];
        foreach (range(1, 60) as $step) {
            $row = $any($rows);
            match (mt_rand(0, 4)) {
                0, 1 => $row->is_labour ?: $row->labours()->create(['amount' => $any([null, '0', '30', '45.50']), 'quantity' => $any([null, '4']), 'estimate_line_id' => $any([null, $this->line->id, $other->id]), 'user_id' => $this->people['finance']->id, 'form_key' => $this->key()]),
                2, 3 => MontageAnswer::create(['deal_id' => $any($deals)->id, 'invoice_line_id' => $row->id, 'answer' => $any(['same', 'shared', 'other']), 'user_id' => $this->people['manager']->id]),
                4 => Invoice::whereKey($row->invoice_id)->update(['status' => $any(['posted', 'posted', 'cancelled', 'draft'])]),
            };
            $asked = collect(array_keys($this->wages()->asked))->map(fn (string $pair) => (int) strtok($pair, '.'))->unique()->sort()->values()->all();
            $this->assertSame($asked, Mounting::unanswered()->orderBy('id')->pluck('id')->all(), "step {$step}");
            $seen[implode(',', $asked)] = true;
        }
        $this->assertGreaterThan(3, count($seen));
    }

    /** What the page of the terms says to whoever answers, to whoever divides the price, and to whoever only reads. */
    public function test_the_question_on_the_page_of_the_terms(): void
    {
        $deal = $this->deal('Elşən', 'volume', '5', $this->line);
        $this->accepted($this->line, '100', [$deal->id => '100']);
        $row = $this->billed(true);
        $url = route('deals.show', $deal->id);
        $part = function (string $who) use ($url): string {
            preg_match('#<section id="montaj">.*?</section>#s', $this->switchTo($who)->get($url)->assertOk()->getContent(), $found);

            return $found[0] ?? '';
        };
        $title = $row->invoice->title();
        foreach (['director', 'manager'] as $who) {
            $this->assertStringContainsString('Eyni işdir? Bəli, eyni işdir', $this->said($part($who)), $who);
            $this->assertSame(3, substr_count($part($who), 'type="radio"'));
        }
        $this->assertStringContainsString("Bu işin montajı təchizatçının invoysunda da var: {$title} , Metal MMC, 23.12.2026. Quraşdırılıb: 100 m², 300,00 AZN", $this->said($part('director')));
        foreach (['estimator', 'foreman', 'finance'] as $who) {
            $this->assertStringContainsString('Eyni iş olub-olmadığını layihə rəhbəri yazır. O vaxta qədər ikisi də sayılır.', $this->said($part($who)), $who);
            $this->assertStringNotContainsString('<form', $part($who));
        }
        // Who may not see the money finds neither the sum nor the way to the invoice.
        foreach (['foreman' => false, 'manager' => true] as $who => $opensInvoices) {
            $this->assertStringNotContainsString('300,00', $this->said($part($who)));
            $this->assertSame($opensInvoices, str_contains($part($who), route('invoices.show', $row->invoice_id)), $who);
        }
        // An answer has to be chosen, and it stands there with who has given it.
        $this->switchTo('manager')->from($url)->post(route('deals.montage', [$deal->id, $row->id]), [])->assertRedirect("{$url}#montaj-{$row->id}")->assertSessionHasErrors('answer', null, "montaj-{$row->id}");
        $this->assertStringContainsString('Cavabı seçin.', $this->said($this->from($url)->followingRedirects()->post(route('deals.montage', [$deal->id, $row->id]), [])));
        $this->sameWork($deal, $row, 'same')->assertSessionHasNoErrors()->assertSessionHas('success', 'Cavab yazıldı: Bəli, eyni işdir.');
        $this->assertStringContainsString("Eyni işdir? Bəli, eyni işdir {$this->people['manager']->full_name}, 23.12.2026", $this->said($part('foreman')));
        $this->assertStringContainsString('Cavabı dəyiş', $this->said($part('director')));
        $this->assertStringNotContainsString('Cavabı dəyiş', $this->said($part('finance')));
        $this->assertSame(1, LogEntry::where('text', 'like', '%Eyni işdir? Bəli, eyni işdir')->count());

        // Nobody knows how much of it is installation.
        $second = $this->invoice([[$this->line, '10', '9']])->lines()->sole();
        $this->divide($second, null)->assertSessionHasNoErrors();
        $this->assertStringContainsString('Montajın məbləği invoysda ayrılmayıb. Məbləğ və ya eyni iş olmadığı yazılana qədər ustaya hesablanan haqq maya dəyərinə və borca daxil deyil. Paketi böl', $this->said($part('finance')));
        $this->assertStringContainsString('Montajın məbləği invoysda ayrılmayıb. Məbləği maliyyə əməkdaşı yazır.', $this->said($part('manager')));
        $this->assertStringContainsString('Quraşdırılıb: həcm yazılmayıb', $this->said($part('foreman')));
        $this->sameWork($deal, $second, 'shared', 'director')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('daxil deyil', $this->said($part('finance')));
        // What the supplier has done is taken out of the volume of the master, and nobody has written how much that is.
        $this->assertStringContainsString('Təchizatçının nə qədər quraşdırdığı yazılmayıb, ona görə ustanın həcmindən heç nə çıxılmır.', $this->said($part('manager')));
        $this->divide($second, null, '10')->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('çıxılmır', str_replace('iki dəfə sayılmır', '', $this->said($part('manager'))));

        // A colleague has answered since: his answer stays, and the page says so.
        $old = Mounting::seenAnswer(null);
        $this->switchTo('manager')->from($url)->post(route('deals.montage', [$deal->id, $second->id]), ['answer' => 'other', 'version' => $old])->assertSessionHasErrors('project');
        // The same answer again is no news.
        $this->post(route('deals.montage', [$deal->id, $second->id]), ['answer' => 'shared', 'version' => $old])->assertSessionHasNoErrors();
        $this->assertSame(['same', 'shared'], MontageAnswer::orderBy('id')->pluck('answer')->all());
        $this->post(route('deals.montage', [$deal->id, $second->id]), ['answer' => 'bəlkə', 'version' => $old])->assertSessionHasErrors('answer', null, "montaj-{$second->id}");
    }

    /** Whoever cancels an invoice reads first whose work is going to count again. */
    public function test_the_question_before_cancelling_names_the_masters(): void
    {
        $row = $this->billed(true);
        [$same, $other, $shared, $idle] = array_map(fn (string $name) => $this->deal($name, 'fixed', '900', $this->line), ['Elşən', 'Rauf', 'Tural', 'Vaqif']);
        foreach ([[$same, 'same'], [$other, 'other'], [$shared, 'shared']] as [$deal, $answer]) {
            $this->accrue($deal, who: 'director');
            $this->sameWork($deal, $row, $answer)->assertSessionHasNoErrors();
        }
        $question = function (string $who = 'finance') use (&$row): string {
            preg_match('#<details class="danger".*?</details>#s', $this->switchTo($who)->get(route('invoices.show', $row->invoice_id))->assertOk()->getContent(), $found);

            return $this->said($found[0] ?? '');
        };
        $this->assertStringContainsString('Montajı bu invoysda olan ustaların işi yenidən maya dəyərinə və borca yazılacaq: Elşən, Darvazanın quraşdırılması (B01-014) Səbəb', $question());
        $this->assertStringNotContainsString('Rauf', $question());
        $this->assertSame('', $question('manager'));
        // What the supplier has installed turns out to be another work: the answer about the first one says nothing any more, and it counts again as soon as that is the work again.
        $counted = fn () => (string) $this->wages()->of($this->project->id)->accrued;
        $panel = $this->line('16', '500', more: ['name' => 'Panellərin quraşdırılması', 'kind' => 'work']);
        $this->assertSame('2400.00', $counted());
        $this->divide($row, '300', '100', ['movqe' => $panel->ref(), 'reason' => 'Panellərdir'])->assertSessionHasNoErrors();
        $this->assertStringNotContainsString('ustaların işi', $question());
        $this->assertSame('2700.00', $counted());
        $this->divide($row, '300', '100', ['movqe' => $this->line->ref(), 'reason' => 'Darvazadır'])->assertSessionHasNoErrors();
        $this->assertStringContainsString('yazılacaq: Elşən, Darvazanın quraşdırılması (B01-014) Səbəb', $question());
        $this->assertSame('2400.00', $counted());
        // Nobody knows how much it is: whoever has earned something waits for that, unless it is another work.
        $this->divide($row, null, null, ['reason' => 'Məlum deyil'])->assertSessionHasNoErrors();
        $this->accrue($idle, who: 'director');
        $this->assertStringContainsString('yazılacaq: Elşən, Darvazanın quraşdırılması (B01-014) Vaqif, Darvazanın quraşdırılması (B01-014) Səbəb', $question());
        $held = $this->wages()->of($this->project->id)->debt;
        $this->switchTo('finance')->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame(['1800.00', '3600.00'], [(string) $held, (string) $this->wages()->of($this->project->id)->debt]);
        // An invoice without installation asks what it has always asked.
        $row = $this->invoice([[$this->line, '100', '9']])->lines()->sole();
        $this->assertStringContainsString('avans kimi qalacaq. Səbəb', $question());
    }

    /** There is one thing to do first: the price, if nobody has written it, then the oldest question. Whoever does not write prices begins with the question. */
    public function test_one_main_button_on_the_page_of_the_terms(): void
    {
        $deal = $this->deal('Elşən', 'volume', null, $this->line);
        [$first, $second] = [$this->billed(true), $this->billed(false)];
        $orange = function (string $who) use ($deal): array {
            preg_match_all('#<(?:button|a) class="btn ?"[^>]*>([^<]+)<#', $this->switchTo($who)->get(route('deals.show', $deal->id))->assertOk()->getContent(), $found);

            return $found[1];
        };
        $this->assertSame([['Qiyməti yaz'], ['Cavabı yaz']], [$orange('director'), $orange('manager')]);
        $this->price($deal, '5', '2026-12-23')->assertSessionHasNoErrors();
        $this->assertSame(['Cavabı yaz'], $orange('director'));
        $this->sameWork($deal, $first, 'other')->assertSessionHasNoErrors();
        $this->assertSame(['Cavabı yaz'], $orange('director'));
        $this->sameWork($deal, $second, 'other')->assertSessionHasNoErrors();
        $this->assertSame([], $orange('director'));
    }

    // Rights

    public function test_who_writes_about_installation(): void
    {
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $row = $this->billed(true);
        $draft = $this->invoice([[$this->line, '5', '9']], post: false);
        [$writes, $answers] = [['director', 'finance'], ['director', 'manager']];
        $actions = [
            ['get', route('invoices.montage', $draft->id), $writes], ['get', route('invoices.montage', [$draft->id, $this->project->id]), $writes], ['post', route('invoices.montage', [$draft->id, $this->project->id]), $writes],
            ['get', route('invoices.split', [$row->invoice_id, $row->id]), $writes], ['post', route('invoices.split', [$row->invoice_id, $row->id]), $writes], ['post', route('invoices.unsplit', [$row->invoice_id, $row->id]), $writes],
            ['post', route('deals.montage', [$deal->id, $row->id]), $answers],
        ];
        foreach (['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'] as $role) {
            $this->switchTo($role);
            foreach ($actions as [$method, $url, $allowed]) {
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url)->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
        }
        $this->assertSame([1, 0, 2], [InvoiceLineLabour::count(), MontageAnswer::count(), InvoiceLine::count()]);
        // The buyer reads the prices of the invoice, a manager without the right to them only that there is installation in it.
        $said = fn (string $who) => $this->said($this->switchTo($who)->get(route('invoices.show', $row->invoice_id))->assertOk()->assertDontSee('/bol/'));
        $this->assertStringContainsString('Montaj 300,00 AZN, material 600,00 AZN', $said('buyer'));
        $this->assertStringContainsString('Qiymətə montaj da daxildir: 100 m²', $said('manager'));
        $this->assertStringNotContainsString('300,00', $said('manager'));
        // A draft belongs to its author, whatever the role of the other one is.
        foreach ([['get', route('invoices.montage', $draft->id)], ['get', route('invoices.split', [$draft->id, $draft->lines()->sole()->id])], ['post', route('invoices.split', [$draft->id, $draft->lines()->sole()->id])]] as [$method, $url]) {
            $this->assertSame(404, $this->switchTo('director')->{$method}($url)->getStatusCode(), $url);
        }
    }

    /** How much of the price is installation, what the goods cost without it, why that was changed, and what the master earns: looked for on every page that any role opens. */
    public function test_nobody_else_finds_a_sum_of_it(): void
    {
        $door = $this->line('15', '40', more: ['name' => 'Metal qapı', 'unit' => 'ədəd']);
        $order = $this->ordered($this->line, '7', '55.13');
        $receipt = $this->receive($order, '7');
        $this->move($this->line, 'ver', '7')->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '5.83', $this->line, ['starts_on' => '2026-12-01']);
        $this->worked('7', [$deal->id => '7']);
        $invoice = $this->invoice([[$this->line, '7', '61.37'], [$door, '3', '71.11']], ['total' => '694.79'], post: false);
        $this->addMontage($invoice, $door, '3', '17.29');
        $this->postInvoice($invoice)->assertSessionHasNoErrors();
        [$tiles, $doors] = $invoice->lines()->orderBy('id')->get()->all();
        foreach ([[$tiles, '123.45', '133.77', '7'], [$doors, '19.31', '21.17', '3']] as [$row, $first, $then, $quantity]) {
            $this->divide($row, $first, $quantity)->assertSessionHasNoErrors();
            $this->divide($row, $then, $quantity, ['reason' => "Aktda {$then} yazılıb"])->assertSessionHasNoErrors();
        }
        $this->sameWork($deal, $tiles, 'same')->assertSessionHasNoErrors();

        // On the invoice: its prices, how each of them is divided, and why; to the buyer and to finance, too.
        $bill = ['61,37', '429,59', '71,11', '213,33', '17,29', '51,87', '123,45', '133,77', '133.77', '295,82', '19,31', '21,17', '21.17', '192,16'];
        // On the pages of the stock: 295,82 ÷ 7 is what a piece has cost without its installation.
        [$goods, $wages] = [['42,26', '42.26', '295,82', '55,13'], ['5,83', '40,81', '133,77']];
        $may = ['director' => [...$bill, ...$goods, ...$wages], 'finance' => [...$bill, ...$wages, '55,13'], 'buyer' => [...$bill, '55,13'], 'pricer' => $goods];
        // Whoever sees what everything costs reads in the reports what the installation has cost, too: of the tiles, together with them, and of the doors. No price of an invoice and nothing of the master.
        $reports = ['pricer' => ['133,77', '429,59', '21,17', '51,87']];
        [$id, $ref] = [$this->project->id, $this->line->ref()];
        $pages = [
            route('invoices'), route('invoices.show', $invoice->id), route('invoices.split', [$invoice->id, $tiles->id]), route('suppliers.show', $this->supplier->id), route('payments'), route('deals', $id), route('deals.show', $deal->id), route('performers.show', $deal->performer_id),
            route('stock', $id), route('stock.item', [$id, $ref]), route('stock.item', [$id, $door->ref()]), route('receipts.show', $receipt->id), route('orders.show', $order->id), route('reports', $id), route('projects.show', $id), route('home'), route('panel'),
            ...array_map(fn (string $figure) => route('panel.show', [$id, $figure]), ['odenilib', 'borc']), ...array_map(fn (string $report) => route($report, ['layihe' => $id, 'dovr' => 'butun']), ['summary.plan', 'summary.costs', 'summary.statement', 'summary.customers']), route('projects.result', $id), route('tasks'), route('notices'), route('journal'), route('estimates.show', $this->line->estimate_id), ...array_map(fn (string $words) => route('search', ['q' => $words]), ['INV', 'qalıq B01-014', 'montaj', 'borc Metal']), route('cabinet.show', $id),
        ];
        foreach (['director', 'admin', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'pricer', 'finance', 'customer'] as $role) {
            $this->switchTo($role);
            [$all, $mine] = ['', $may[$role] ?? []];
            foreach ($pages as $url) {
                $page = str_replace("\u{00A0}", ' ', self::withoutMarks((string) $this->get($url)->getContent()));
                $all .= $page;
                foreach (array_diff([...$bill, ...$goods, ...$wages], $mine, str_contains($url, '/yekun-hesabatlar/') ? $reports[$role] ?? [] : []) as $secret) {
                    $this->assertStringNotContainsString($secret, $page, "{$url} for {$role}");
                }
            }
            // The words that were looked for are really what the pages say to those who may know.
            foreach ($mine as $secret) {
                if (! str_contains($secret, '.')) {
                    $this->assertStringContainsString($secret, $all, "{$secret} for {$role}");
                }
            }
        }
        $this->assertSame([], preg_grep('/\b(123|133|295|19|21|192|42|40|5)[.,](45|77|82|31|17|16|26|81|83)\b/', LogEntry::pluck('text')->all()));
    }

    public function test_what_belongs_to_others_does_not_exist(): void
    {
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $row = $this->billed(true);
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['finance']->id, $this->people['manager']->id]);
        $theirs = $this->invoice([[$this->line, '5', '9'], [$this->line('14', '500', project: $bridge), '6', '9']]);
        $stranger = $this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director), costs: true);
        $bridge->members()->attach($stranger->id);
        $this->switchTo($stranger);
        [$mine, $foreign] = [$theirs->lines()->where('project_id', $bridge->id)->sole(), $theirs->lines()->where('project_id', $this->project->id)->sole()];
        // Of a shared invoice only the line of his own project is there.
        $this->get(route('invoices.split', [$theirs->id, $mine->id]))->assertOk();
        foreach ([
            ['get', route('invoices.split', [$theirs->id, $foreign->id])], ['post', route('invoices.split', [$theirs->id, $foreign->id])], ['post', route('invoices.unsplit', [$theirs->id, $foreign->id])],
            ['get', route('invoices.split', [$row->invoice_id, $row->id])], ['post', route('invoices.split', [$row->invoice_id, $row->id])], ['post', route('invoices.unsplit', [$row->invoice_id, $row->id])],
            // The line of one invoice under the number of another.
            ['get', route('invoices.split', [$theirs->id, $row->id])], ['get', route('invoices.split', [$row->invoice_id, $mine->id])],
            ['post', route('deals.montage', [$deal->id, $row->id])], ['post', route('deals.montage', [$deal->id, $mine->id])],
        ] as [$method, $url]) {
            $this->assertSame(404, $this->{$method}($url)->getStatusCode(), "{$method} {$url}");
        }
        // His own draft takes no work of a foreign project.
        $this->switchTo($stranger)->post(route('invoices.create'), $this->invoiceForm('10'))->assertSessionHasNoErrors();
        $draft = Invoice::where('user_id', $stranger->id)->sole();
        $this->get(route('invoices.montage', [$draft->id, $this->project->id]))->assertNotFound();
        $this->post(route('invoices.montage', [$draft->id, $this->project->id]), ['movqe' => $this->line->ref(), 'quantity' => '1', 'price' => '1', 'form_key' => $this->key()])->assertNotFound();
        $this->assertSame([1, 0, 0], [InvoiceLineLabour::count(), MontageAnswer::count(), $draft->lines()->count()]);
        // An answer about an invoice that has nothing to do with these terms.
        $this->switchTo('manager')->from(route('deals.show', $deal->id))->post(route('deals.montage', [$deal->id, $foreign->id]), ['answer' => 'same', 'version' => Mounting::seenAnswer(null)])->assertSessionHasErrors('project');
        $this->assertSame(0, MontageAnswer::count());
    }

    /** What is closed or cancelled is read and not written, and a line of installation is not divided again. */
    public function test_a_cancelled_invoice_and_a_closed_project(): void
    {
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $own = $this->billed(false);
        $url = fn (InvoiceLine $row, string $name = 'split') => route("invoices.{$name}", [$row->invoice_id, $row->id]);
        $this->switchTo('finance')->get($url($own))->assertNotFound();
        $this->post($url($own), ['amount' => '10', 'form_key' => $this->key()])->assertNotFound();
        $free = $this->invoice([[$this->line, '5', '0'], [$this->line('15', '10'), '1', '5']])->lines()->orderBy('id')->first();
        $this->get($url($free))->assertRedirect(route('invoices.show', $free->invoice_id))->assertSessionHas('warning', 'Əvvəl bu materialın miqdarını və qiymətini yazın.');
        $this->assertSame(1, substr_count($this->get(route('invoices.show', $free->invoice_id))->getContent(), 'Paketi böl'));

        [$row, $gone] = [$this->billed(true), $this->billed(true)];
        $this->switchTo('finance')->post(route('invoices.cancel', $gone->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->get(route('invoices.show', $gone->invoice_id))->assertOk()->assertDontSee('/bol/');
        foreach ([$this->get($url($gone)), $this->post($url($gone), ['amount' => '10', 'form_key' => $this->key()]), $this->post($url($gone, 'unsplit'), ['reason' => 'x'])] as $answer) {
            $answer->assertRedirect(route('invoices.show', $gone->invoice_id))->assertSessionHas('warning', 'Bu invoys ləğv edilib. Onun qiymətləri dəyişmir.');
        }
        $this->switchTo('manager')->from(route('deals.show', $deal->id))->post(route('deals.montage', [$deal->id, $gone->id]), ['answer' => 'same', 'version' => Mounting::seenAnswer(null)])->assertSessionHasErrors('project');

        $this->closeProject()->assertSessionHasNoErrors();
        $this->switchTo('finance')->get(route('invoices.show', $row->invoice_id))->assertOk()->assertSee('Montaj 300,00')->assertDontSee('/bol/')->assertDontSee('İnvoysu ləğv et');
        foreach ([$this->get($url($row)), $this->post($url($row), ['amount' => '10', 'form_key' => $this->key()]), $this->post($url($row, 'unsplit'), ['reason' => 'x']), $this->switchTo('manager')->post(route('deals.montage', [$deal->id, $row->id]), ['answer' => 'same'])] as $answer) {
            $answer->assertRedirect(route('projects.show', $this->project->id));
        }
        $page = $this->said($this->get(route('deals.show', $deal->id))->assertOk());
        $this->assertStringContainsString('Təchizatçının montajı', $page);
        $this->assertStringNotContainsString('Cavabı yaz', $page);
        $this->assertSame([2, 0], [InvoiceLineLabour::count(), MontageAnswer::count()]);
    }

    /** However many invoices have the same work in them, the page of the terms asks the database the same number of times. */
    public function test_many_invoices_about_one_work(): void
    {
        $deal = $this->deal('Elşən', 'volume', '3', $this->line);
        $this->sameWork($deal, $this->billed(true), 'shared')->assertSessionHasNoErrors();
        $asked = 0;
        DB::listen(function () use (&$asked): void {
            $asked++;
        });
        $count = function (string $who, string $url) use (&$asked): int {
            $this->switchTo($who)->get($url)->assertOk();
            $asked = 0;
            $this->get($url)->assertOk();

            return $asked;
        };
        $all = fn () => [$count('director', route('deals.show', $deal->id)), $count('manager', route('tasks')), $count('director', route('summary.costs', ['layihe' => $this->project->id, 'dovr' => 'butun']))];
        $this->billed(false);
        $few = $all();
        foreach (range(1, 3) as $more) {
            $this->billed($more !== 2);
        }
        $this->assertSame($few, $all());
        // Nor does the page of an invoice for more prices that were divided, and divided again.
        $lines = array_map(fn (int $code) => [$this->line((string) $code, '500', more: ['name' => "Panel {$code}"]), '10', '9'], range(30, 35));
        $asks = function (array $lines) use ($count): int {
            $invoice = $this->invoice($lines);
            foreach ($invoice->lines()->get() as $row) {
                $this->divide($row, '30')->assertSessionHasNoErrors();
                $this->divide($row, '20', more: ['reason' => 'Akt üzrə'])->assertSessionHasNoErrors();
            }

            return $count('finance', route('invoices.show', $invoice->id));
        };
        $this->assertSame($asks(array_slice($lines, 0, 2)), $asks($lines));
    }
}
