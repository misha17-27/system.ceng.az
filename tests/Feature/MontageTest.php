<?php

namespace Tests\Feature;

use App\Models\Accrual;
use App\Models\Deal;
use App\Models\EstimateLine;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineLabour;
use App\Models\LogEntry;
use App\Models\MontageAnswer;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use App\Support\Labour\Mounting;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
    private function delivered(): void
    {
        $this->receive($this->ordered($this->line, '100', '9'), '100');
        $this->move($this->line, 'ver', '100')->assertSessionHasNoErrors();
    }

    /**
     * A day of work: so much was done, and as much material went into it.
     *
     * @param  array<int, string>  $volumes  see workedBy()
     */
    private function worked(string $quantity, array $volumes = [], int $daysAgo = 0): void
    {
        $report = $this->reported([[$this->line, $quantity]], [[$this->line, $quantity]], $daysAgo);
        $this->workedBy($report, $volumes);
        $this->approve($report)->assertSessionHasNoErrors();
        if ($volumes && ! Accrual::where('report_id', $report->id)->exists()) {
            Accruing::ofReport($report->refresh(), null, $this->people['manager']);
        }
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

    /** The example of the task, both ways of writing it. */
    public function test_an_order_at_nine_and_an_invoice_with_installation(): void
    {
        foreach ([4 => false, 2 => true] as $day => $isOnePrice) {
            $this->line = $this->line("15.{$day}", '500');
            $before = [$this->cost(), (string) $this->debt()->debt()];
            $more = fn (string $now, string $was) => (string) decimal($now)->minus($was)->toScale(2);
            $this->delivered();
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
}
