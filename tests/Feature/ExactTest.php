<?php

namespace Tests\Feature;

use App\Models\DrawingLine;
use App\Support\Exact;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** The database counts sums itself, and gets the same as BigDecimal to the last digit, in SQLite and in PostgreSQL. */
class ExactTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** @var array<string, mixed> a line of an estimate, whose numbers do not matter */
    private array $like;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
        $this->like = $this->line('0', '1')->getAttributes();
    }

    /** @param list<array{string, ?string}> $rows quantity and price */
    private function check(array $rows): void
    {
        $like = $this->like;
        DB::table('estimate_lines')->delete();
        DB::table('estimate_lines')->insert(array_map(fn (int $key) => [...$like, 'id' => $like['id'] + $key + 1, 'seq' => $key + 1, 'quantity' => $rows[$key][0], 'sale_price' => $rows[$key][1]], array_keys($rows)));
        [$quantity, $money] = [BigDecimal::zero(), BigDecimal::zero()];
        foreach ($rows as [$one, $price]) {
            $quantity = $quantity->plus($one);
            $money = $money->plus($price === null ? 0 : BigDecimal::of($one)->multipliedBy($price)->toScale(2, RoundingMode::HalfUp));
        }
        $found = DB::table('estimate_lines')->select([Exact::sum('quantity', 'quantity'), Exact::money('quantity', 'sale_price', 'money')])->first();
        $this->assertSame([(string) $quantity->toScale(4), (string) $money->toScale(4)], [(string) decimal($found->quantity), (string) decimal($found->money)]);
    }

    public function test_sums_are_exact_to_the_last_digit(): void
    {
        $this->check([]);
        $this->check([['0.0001', null]]);
        // A float knows none of these numbers, and every one of them stands on the edge of a qəpik.
        $this->check([['1', '1.005'], ['1', '0.285'], ['3', '0.115'], ['0.5', '0.01'], ['0.1', '0.05'], ['0.0001', '50'], ['0.0001', '49.9999'], ['1.1', '1.15'], ['2.675', '1']]);
        $this->check(array_fill(0, 300, ['0.1', '0.1']));
        // Large numbers next to the smallest ones.
        $this->check([['9999999999.9999', '0.0001'], ['0.0001', '9999999999.9999'], ['12345678.9012', '98765.4321'], ['1000000', '1000000'], ['0.0001', '0.0001']]);
        // A sum may be of differences.
        $this->check([['-12345678.9012', null], ['0.0001', null], ['-0.3', null]]);
        mt_srand(7);
        $number = fn (int $most) => (string) BigDecimal::ofUnscaledValue(mt_rand(1, 10 ** mt_rand(1, $most)), mt_rand(0, 4));
        foreach (range(1, 20) as $round) {
            $this->check(array_map(fn () => [$number(6), mt_rand(0, 9) ? $number(5) : null], range(1, 150)));
        }
    }

    /** SQLite gives numbers with a fraction as floats. */
    public function test_rows_that_are_written_together_keep_every_digit(): void
    {
        $this->volume($this->drawing(), $this->line('1', '1'), '9999999999.1234');
        DB::table('drawing_lines')->update(['per' => '0.166667', 'factor' => '1234567.891234']);
        $row = (array) DB::table('drawing_lines')->sole();
        rewrite('drawing_lines', [['name' => 'Boru'] + $row]);
        $this->assertEquals(['name' => 'Boru'] + $row, (array) DB::table('drawing_lines')->sole());
        $this->assertSame(['9999999999.1234', '0.166667', '1234567.891234'], array_values(DrawingLine::sole()->only(['quantity', 'per', 'factor'])));
    }

    public function test_absurd_numbers_do_not_stop_the_page(): void
    {
        $line = $this->line('1', '9999999999.9999', more: ['sale_price' => '9999999999.9999']);
        $line->replicate()->forceFill(['seq' => '2'])->save();
        $found = DB::table('estimate_lines')->select(Exact::money('quantity', 'sale_price', 'money'))->first();
        $this->assertTrue(decimal($found->money)->isGreaterThan('10000000000000000'));
    }
}
