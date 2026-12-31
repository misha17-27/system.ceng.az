<?php

namespace Tests\Feature;

use App\Models\EstimateLine;
use App\Models\StockMovement;
use App\Support\Money\ProjectMoney;
use App\Support\Supply\ItemStock;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** What moves from one building to another keeps its price, and the money of the project stays what was paid to the suppliers. */
class TransferPriceTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function transfer(EstimateLine $from, EstimateLine $to, string $quantity): int
    {
        $id = DB::table('transfers')->insertGetId([
            'project_id' => $this->project->id, 'number' => 1 + DB::table('transfers')->count(), 'site_id' => $from->site_id, 'estimate_line_id' => $from->id, 'to_site_id' => $to->site_id, 'to_line_id' => $to->id,
            'owner' => 'company', 'quantity' => $quantity, 'happened_on' => today(), 'reason' => 'x', 'status' => 'confirmed', 'user_id' => $this->people['manager']->id, 'form_key' => $this->key(),
        ]);
        foreach ([[$from, 'stock', null], [$to, null, 'stock']] as [$item, $out, $in]) {
            $movement = new StockMovement(['project_id' => $this->project->id, 'owner' => 'company', 'kind' => 'transfer', 'from_place' => $out, 'to_place' => $in, 'quantity' => $quantity, 'transfer_id' => $id, 'user_id' => $this->people['manager']->id, 'happened_on' => today()]);
            $movement->setItem($item)->save();
        }

        return $id;
    }

    private function takeBack(int $id): void
    {
        DB::table('transfers')->where('id', $id)->update(['status' => 'cancelled']);
        foreach (StockMovement::with(StockMovement::ITEM)->where('transfer_id', $id)->get() as $movement) {
            $back = new StockMovement([...$movement->only(['project_id', 'owner', 'kind', 'quantity', 'transfer_id']), 'from_place' => $movement->to_place, 'to_place' => $movement->from_place, 'reverses_id' => $movement->id, 'user_id' => $movement->user_id, 'happened_on' => today()]);
            $back->setItem($movement->item())->save();
        }
    }

    public function test_the_examples(): void
    {
        [$a, $b, $c] = [$this->line('14', '99999', 'B01'), $this->line('14', '99999', 'B02'), $this->line('14', '99999', 'B03')];
        // 10 000 at 0,05 and 20 000 at 0,0501 are 1 502.
        $this->bring($a, '10000', '0,05');
        $this->bring($a, '20000', '0,0501');
        $this->transfer($a, $b, '30000');
        $this->assertNumbers(['0', '1502'], [$this->stock($a)->value(), $this->stock($b)->value()]);
        // Nothing was bought for B02 itself.
        $this->assertNumbers(['1502', '0'], [$this->stock($a)->boughtValue(), $this->stock($b)->boughtValue()]);

        [$a, $b] = [$this->line('15', '999', 'B01'), $this->line('15', '999', 'B02')];
        $dear = $this->bring($a, '100', '10');
        $this->bring($a, '100', '1');
        $this->transfer($a, $b, '150');
        $this->move($a, 'techizatciya', '50', ['receipt_line_id' => $dear->lines->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '600'], [$this->stock($a)->value(), $this->stock($b)->value()]);

        // Its price is not known yet; then the invoice comes, and then it is cancelled.
        [$a, $b] = [$this->line('16', '999', 'B01'), $this->line('16', '999', 'B02')];
        $this->bring($a, '100');
        $this->transfer($a, $b, '50');
        $this->assertNumbers(['unknown', 'unknown'], [$this->stock($a)->value(), $this->stock($b)->value()]);
        $this->invoice([[$a, '100', '12']]);
        $this->assertNumbers(['600', '600'], [$this->stock($a)->value(), $this->stock($b)->value()]);
        // On, and a part of it back.
        $on = $this->transfer($b, $c, '20');
        $this->transfer($c, $b, '5');
        $this->assertNumbers(['600', '420', '180'], [$this->stock($a)->value(), $this->stock($b)->value(), $this->stock($c)->value()]);
        // Round in a circle.
        $this->transfer($c, $a, '15');
        $this->assertNumbers(['780', '420', '0'], [$this->stock($a)->value(), $this->stock($b)->value(), $this->stock($c)->value()]);
    }

    public function test_whatever_happens_the_money_is_what_was_paid(): void
    {
        mt_srand(20261225);
        foreach (range(1, 12) as $round) {
            $lines = array_map(fn (int $number) => $this->line((string) (100 * $round + 7), '99999', "B0{$number}"), range(1, 5));
            [$moves, $receipts, $low, $high] = [[], [], null, null];
            foreach (range(1, 28) as $step) {
                [$a, $b] = array_map(fn (int $index) => $lines[$index], (array) array_rand($lines, 2));
                if (mt_rand(0, 1)) {
                    [$a, $b] = [$b, $a];
                }
                $here = $this->stock($a)->at('stock');
                $some = fn (BigDecimal $of) => (string) BigDecimal::max(1, $of->multipliedBy(mt_rand(1, 10))->quotient(10));
                switch (mt_rand(0, 9)) {
                    case 0: case 1: case 2:
                        $price = (string) (mt_rand(1, 300000) / 10000);
                        $receipts[] = $this->bring($a, (string) mt_rand(10, 400), mt_rand(0, 3) ? str_replace('.', ',', $price) : null);
                        break;
                    case 3: case 4: case 5: case 6:
                        if ($here->isPositive()) {
                            $moves[] = $this->transfer($a, $b, $some($here));
                        }
                        break;
                    case 7:
                        if ($here->isPositive()) {
                            $this->move($a, 'ver', $n = $some($here))->assertSessionHasNoErrors();
                            $this->useOnSite($a, $n);
                        }
                        break;
                    case 8:
                        // May be refused when the goods have gone on.
                        if ($receipts) {
                            $this->switchTo('storekeeper')->post(route('receipts.cancel', $receipts[array_rand($receipts)]->id), ['reason' => 'x']);
                        }
                        break;
                    case 9:
                        if ($moves) {
                            $index = array_rand($moves);
                            $in = StockMovement::with(StockMovement::ITEM)->where('transfer_id', $moves[$index])->whereNotNull('to_place')->whereNull('reverses_id')->sole();
                            if ($this->stock($in->item())->at('stock')->isGreaterThanOrEqualTo($in->quantity)) {
                                $this->takeBack($moves[$index]);
                                unset($moves[$index]);
                            }
                        }
                }
            }
            // The rest of the prices comes with invoices.
            foreach ($lines as $line) {
                $open = DB::table('receipt_lines')->join('stock_movements', 'stock_movements.receipt_line_id', '=', 'receipt_lines.id')->where('receipt_lines.estimate_line_id', $line->id)
                    ->where('kind', 'receipt')->whereNull('reverses_id')->whereNotExists(fn ($query) => $query->from('stock_movements as back')->whereColumn('back.reverses_id', 'stock_movements.id'))->sum('receipt_lines.quantity');
                if ($open > 0) {
                    $this->invoice([[$line, (string) $open, (string) mt_rand(1, 30)]]);
                }
            }
            $all = Supply::stock($this->project->id);
            [$paid, $kept, $parts] = [BigDecimal::zero(), BigDecimal::zero(), 0];
            foreach ($lines as $line) {
                $stock = $all[$line->ref()] ?? new ItemStock;
                $alone = $this->stock($line);
                $this->assertSame([(string) $stock->value(), (string) $stock->usedValue()], [(string) $alone->value(), (string) $alone->usedValue()]);
                [$priced, $cost] = $stock->own();
                $paid = $paid->plus($cost);
                foreach ([$stock->value(), $stock->usedValue()] as $value) {
                    $this->assertNotNull($value);
                    $this->assertFalse($value->isNegative());
                    $kept = $kept->plus($value);
                    $parts++;
                }
            }
            $this->assertTrue($paid->minus($kept)->abs()->isLessThanOrEqualTo(BigDecimal::of('0.005')->multipliedBy($parts)->plus('0.0001')), "round {$round}: paid {$paid}, kept {$kept}");
        }
        $this->assertGreaterThan(20, DB::table('transfers')->count());
    }

    /** 900 for a hundred, 300 of it is installation. 40 have gone to another building, and 30 of them were used up there. */
    public function test_goods_that_were_sold_with_their_installation(): void
    {
        [$a, $b] = [$this->line('14', '999', 'B01'), $this->line('14', '999', 'B02')];
        $this->receive($this->ordered($a, '100', '9'), '100');
        $this->transfer($a, $b, '40');
        $this->move($b, 'ver', '30');
        $this->useOnSite($b, '30');
        $this->assertNumbers(['540', '90', '270'], [$this->stock($a)->value(), $this->stock($b)->value(), $this->stock($b)->usedValue()]);
        $row = $this->invoice([[$a, '100', '9']])->lines()->sole();
        $this->divide($row, '300')->assertSessionHasNoErrors();
        foreach ([Supply::stock($this->project->id), [$a->ref() => $this->stock($a), $b->ref() => $this->stock($b)]] as $stock) {
            $this->assertNumbers(['360', '60', '180', '600', '0'], [$stock[$a->ref()]->value(), $stock[$b->ref()]->value(), $stock[$b->ref()]->usedValue(), $stock[$a->ref()]->boughtValue(), $stock[$b->ref()]->boughtValue()]);
        }
        $this->switchTo('finance')->post(route('invoices.cancel', $row->invoice_id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertNumbers(['540', '90', '270'], [$this->stock($a)->value(), $this->stock($b)->value(), $this->stock($b)->usedValue()]);
    }

    /** Whatever was moved, used up and given back, before the invoice came or after it: the goods and their installation together have cost what is owed for them. */
    public function test_goods_and_their_installation_cost_what_is_owed(): void
    {
        mt_srand(20261227);
        [$owed, $divided, $before, $after] = [BigDecimal::zero(), 0, 0, 0];
        foreach (range(1, 3) as $round) {
            $lines = array_map(fn (int $number) => $this->line((string) (100 * $round + 9), '99999', "B0{$number}"), range(1, 3));
            foreach ($lines as $line) {
                foreach (range(1, mt_rand(1, 2)) as $delivery) {
                    $quantity = mt_rand(10, 300);
                    $isOrdered = mt_rand(0, 2) > 0;
                    $receipt = $isOrdered ? $this->receive($this->ordered($line, (string) $quantity, (string) (mt_rand(100, 9000) / 100)), (string) $quantity) : $this->bring($line, (string) $quantity);
                    $back = function (int $most) use ($line, $receipt): int {
                        $this->travel(1)->days();
                        $some = mt_rand(1, $most);
                        $this->move($line, 'techizatciya', (string) $some, ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Zay'])->assertSessionHasNoErrors();
                        $this->travel(1)->days();

                        return $some;
                    };
                    if (mt_rand(0, 2) === 0) {
                        [$quantity, $before] = [$quantity - $back($quantity - 1), $before + 1];
                    }
                    $row = $this->invoice([[$line, (string) $quantity, (string) (mt_rand(100, 9000) / 100)]])->lines()->sole();
                    $part = $row->total()->multipliedBy(mt_rand(1, 99))->dividedBy(100, 2, RoundingMode::Up);
                    // Without installation the price of the order stays, and then the goods do not cost what is owed.
                    if ($isOrdered || mt_rand(0, 1)) {
                        $this->divide($row, (string) $part)->assertSessionHasNoErrors();
                        $divided++;
                    }
                    if (mt_rand(0, 1)) {
                        $back($quantity);
                        $after++;
                    }
                    $this->travel(1)->days();
                }
            }
            foreach (range(1, 4) as $step) {
                [$a, $b] = array_map(fn (int $index) => $lines[$index], (array) array_rand($lines, 2));
                $here = $this->stock($a)->at('stock')->toScale(0, RoundingMode::Down)->toInt();
                if ($here > 0) {
                    $this->transfer($a, $b, (string) ($some = mt_rand(1, $here)));
                    if (mt_rand(0, 1)) {
                        $this->move($b, 'ver', (string) $some)->assertSessionHasNoErrors();
                        $this->useOnSite($b, (string) $some);
                    }
                }
            }
            $stock = Supply::stock($this->project->id);
            [$cost, $sums] = [$this->wages()->of($this->project->id)->montage, 0];
            foreach ($stock as $ref => $here) {
                [$cost, $sums] = [$cost->plus($here->value())->plus($here->usedValue()), $sums + 2];
            }
            foreach ($lines as $line) {
                $alone = $this->stock($line);
                $this->assertSame([(string) $stock[$line->ref()]->value(), (string) $stock[$line->ref()]->usedValue()], [(string) $alone->value(), (string) $alone->usedValue()]);
            }
            // Every sum on its own is rounded to a qəpik: of the goods, of what went back, and of its installation.
            [$owed, $sums] = [$this->debt()->debt(), $sums + 2 * $after];
            $this->assertTrue($cost->minus($owed)->abs()->isLessThanOrEqualTo(BigDecimal::of('0.005')->multipliedBy($sums)->plus('0.0001')), "round {$round}: cost {$cost}, owed {$owed}");
        }
        $this->assertTrue($owed->isGreaterThan(1000) && $divided > 5 && $before > 2 && $after > 2, "{$owed}, {$divided}, {$before}, {$after}");
    }

    public function test_how_often_the_database_is_asked(): void
    {
        [$a, $b] = [$this->line('14', '999', 'B01'), $this->line('14', '999', 'B02')];
        $this->bring($a, '100', '10');
        $this->bring($b, '100');
        $asked = 0;
        DB::listen(function () use (&$asked): void {
            $asked++;
        });
        $count = function (callable $work) use (&$asked): int {
            $asked = 0;
            $work();

            return $asked;
        };
        $before = [$count(fn () => Supply::amounts($this->project->id)), $count(fn () => Supply::stock($this->project->id)), $count(fn () => Supply::stock($this->project->id, [$b->ref()]))];
        $this->transfer($a, $b, '50');
        $after = [$count(fn () => Supply::amounts($this->project->id)), $count(fn () => Supply::stock($this->project->id)), $count(fn () => Supply::stock($this->project->id, [$b->ref()]))];
        $this->assertSame([$before[0], $before[1] + 1, $before[2] + 1], $after);
        // Goods whose invoice nobody has laid beside a receipt are gone through receipt by receipt: two questions more, however many they are.
        $row = $this->invoice([[$a, '10', '10']])->lines()->sole();
        $this->bring($a, '5', '10');
        $after = [$after[0], $after[1] + 2, $after[2] + 2];
        $this->assertSame($after, [$count(fn () => Supply::amounts($this->project->id)), $count(fn () => Supply::stock($this->project->id)), $count(fn () => Supply::stock($this->project->id, [$b->ref()]))]);
        $this->divide($row, '20')->assertSessionHasNoErrors();
        $this->assertSame($after[1], $count(fn () => Supply::stock($this->project->id)));
    }

    public function test_a_transfer_may_make_what_was_used_dearer(): void
    {
        [$a, $b] = [$this->line('14', '999', 'B01'), $this->line('14', '999', 'B02')];
        $this->bring($b, '100', '10');
        $this->move($b, 'ver', '100');
        $this->useOnSite($b, '100');
        $this->bring($a, '100', '20');
        $cost = fn () => (string) (new ProjectMoney($this->project))->cost();
        $before = $cost();
        $this->transfer($a, $b, '100');
        $this->assertSame(['1000.00', '1500.00'], [$before, $cost()]);
    }
}
