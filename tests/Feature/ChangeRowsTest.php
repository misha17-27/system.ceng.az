<?php

namespace Tests\Feature;

use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeRows;
use App\Support\Change\Changes;
use App\Support\Change\ChangeSums;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** Step 21: what a person says about a line of the estimate becomes rows, and the rows add up to the difference of the contract, of the planned cost and of the material. */
class ChangeRowsTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** @return list<string> "add 40 at 25" */
    private function rows(string $now, ?string $price, string $done, string $more, ?string $other): array
    {
        $number = fn (?string $value) => $value === null ? null : BigDecimal::of($value);

        return array_map(fn (array $row) => "{$row['what']} ".qty($row['quantity']).' at '.($row['sale_price'] === null ? '?' : qty($row['sale_price'])).($row['was_price'] === null ? '' : ' was '.qty($row['was_price'])),
            ChangeRows::of($number($now), $number($price), $number($done), $number($more), $number($other)));
    }

    /** @return list<string> what a request has written, in the same words */
    private function written(Change $change): array
    {
        return $change->lines()->get()->map(fn (ChangeLine $row) => "{$row->what} ".qty($row->quantity).' at '.qty($row->sale_price).($row->was_price === null ? '' : ' was '.qty($row->was_price)))->all();
    }

    private function sum(Change $change): string
    {
        return azn((new ChangeSums($change->fresh()))->amount());
    }

    // ---- what is said becomes rows

    public function test_what_is_said_about_a_line_becomes_rows(): void
    {
        // The price stays, whether it is written once more or not.
        $this->assertSame(['volume 40 at 25'], $this->rows('500', '25', '0', '40', null));
        $this->assertSame(['volume -15 at 25'], $this->rows('500', '25', '300', '-15', '25.00'));
        // More of it at another price is a line of its own.
        $this->assertSame(['add 40 at 25'], $this->rows('100', '22', '0', '40', '25'));
        // Nothing is done yet: the line itself gets the other price.
        $this->assertSame(['price 500 at 27 was 25'], $this->rows('500', '25', '0', '0', '27'));
        $this->assertSame(['price 480 at 27 was 25', 'volume -20 at 25'], $this->rows('500', '25', '0', '-20', '27'));
        // What is done keeps its price.
        $this->assertSame(['volume -200 at 25', 'add 200 at 27'], $this->rows('500', '25', '300', '0', '27'));
        $this->assertSame(['volume -200 at 25', 'add 150 at 27'], $this->rows('500', '25', '300', '-50', '27'));
        // Free of charge is a price as well.
        $this->assertSame(['add 10 at 0'], $this->rows('100', '22', '0', '10', '0'));
        // Nobody knows the price of the line, and it may still get one.
        $this->assertSame(['price 100 at 25'], $this->rows('100', null, '0', '0', '25'));
        $this->assertSame(['volume 5 at ?'], $this->rows('100', null, '0', '5', null));

        $refused = fn (string ...$said) => $this->refusal(fn () => $this->rows(...$said));
        $this->assertSame(['price' => 'Qalan iş yoxdur, qiymət dəyişmir.'], $refused('500', '25', '500', '0', '27'));
        $this->assertSame(['price' => 'Qalan iş yoxdur, qiymət dəyişmir.'], $refused('500', '25', '480', '-20', '27'));
        $this->assertSame(['quantity' => 'Yeni həcm sıfırdan böyük olmalıdır. Mövqe lazım deyilsə, onu smetadan çıxarın.'], $refused('500', '25', '0', '-500', '25'));
        $this->assertArrayHasKey('quantity', $refused('500', '25', '0', '0', '25'));
    }

    /** Whatever the numbers are, the rows add up to what the estimate becomes less what it was: the volume that is done keeps its price, and the rest gets the new one. */
    public function test_the_rows_always_add_up_to_the_difference(): void
    {
        mt_srand(21);
        $any = fn (int $from, int $to) => BigDecimal::ofUnscaledValue(mt_rand($from * 100, $to * 100), 2);
        $tried = [];
        foreach (range(1, 3000) as $round) {
            [$now, $price, $other] = [$any(1, 900), $any(0, 90), mt_rand(0, 4) ? $any(0, 90) : null];
            $done = mt_rand(0, 2) ? $any(0, 900) : BigDecimal::zero();
            $more = mt_rand(0, 3) ? $any(0, 900)->minus(mt_rand(0, 1) ? $now : 0) : BigDecimal::zero();
            $isOther = $other !== null && ! $other->isEqualTo($price);
            $new = $now->plus($more);
            if (! $new->isPositive() || ! $isOther && $more->isZero() || $isOther && ! $more->isPositive() && $done->isPositive() && $done->isGreaterThanOrEqualTo($new)) {
                continue;
            }
            $rows = ChangeRows::of($now, $price, $done, $more, $other);
            // What stays at the old price, and what is there at the new one.
            $old = match (true) {
                ! $isOther => $new, $more->isPositive() => $now, default => BigDecimal::min($done, $new)
            };
            $money = fn (BigDecimal $volume, BigDecimal $price) => $volume->multipliedBy($price);
            $expected = $money($old, $price)->plus($money($new->minus($old), $other ?? $price))->minus($money($now, $price));
            $sum = array_reduce($rows, fn (BigDecimal $sum, array $row) => $sum->plus($money($row['quantity'], $row['sale_price']))->minus($money($row['quantity'], $row['was_price'] ?? BigDecimal::zero())), BigDecimal::zero());
            $this->assertTrue($sum->isEqualTo($expected), "{$now} at {$price}, done {$done}, {$more} at {$other}");
            $volume = array_reduce($rows, fn (BigDecimal $sum, array $row) => $row['what'] === 'price' ? $sum : $sum->plus($row['quantity']), $now);
            $this->assertTrue($volume->isEqualTo($new));
            $tried[implode(' ', array_column($rows, 'what'))] = true;
        }
        ksort($tried);
        $this->assertSame(['add', 'price', 'price volume', 'volume', 'volume add'], array_keys($tried));
    }

    // ---- what the page writes

    public function test_the_examples_of_the_task(): void
    {
        $this->signed();
        // 100 m² at 22, and 40 more at 25.
        $change = $this->changeRow($this->changeAsked(), $this->line('1', '100'), '40', '25');
        $this->assertSame([['add 40 at 25'], azn('1000')], [$this->written($change), $this->sum($change)]);
        $row = $change->lines()->sole();
        $this->assertSame([null, 'Dam örtüyü', 'Dam işləri', 'both', 'm²', 'B01, yeni'], [$row->estimate_line_id, $row->name, $row->section, $row->kind, $row->unit, $row->code()]);
        // 500 m² at 25, 300 of them are done, and the rest is to cost 27.
        $line = $this->line('2', '500', more: ['sale_price' => '25']);
        $this->approve($this->reported([[$line, '300']]))->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $line, null, '27');
        $this->assertSame([['volume -200 at 25', 'add 200 at 27'], azn('400')], [$this->written($change), $this->sum($change)]);
        // Nothing of the estimate has changed by it.
        $this->assertSame(['500.0000', '25.0000', 2], [$line->refresh()->quantity, $line->sale_price, EstimateLine::count()]);
    }

    public function test_what_is_written_again_replaces_what_was_there(): void
    {
        $this->signed();
        [$line, $other] = [$this->line('1', '500', more: ['sale_price' => '25']), $this->line('2', '10')];
        $change = $this->changeRow($this->changeAsked(), $line, '-20', '27');
        $this->changeRow($change, $other, '5');
        $this->assertSame(['price 480 at 27 was 25', 'volume -20 at 25', 'volume 5 at 22'], $this->written($change));
        $this->changeRow($change, $line, '40', '27');
        $this->assertSame(['volume 5 at 22', 'add 40 at 27'], $this->written($change));
        $this->changeRow($change, $line, isOut: true);
        $this->assertSame(['volume 5 at 22', 'remove -500 at 25'], $this->written($change));
        $this->assertStringContainsString('B01-001 Dam örtüyü, smetadan çıxır', LogEntry::latest('id')->first()->text);

        // Pressed once more nothing happens, and a colleague is not to blame.
        [$ids, $entries] = [$change->lines()->pluck('id')->all(), LogEntry::count()];
        $this->assertFalse(app(Changes::class)->put($change, $this->people['estimator'], $line, ['quantity' => null, 'price' => null, 'isOut' => true], fn () => $this->fail('Nobody has changed anything.')));
        $this->assertSame([$ids, $entries], [$change->lines()->pluck('id')->all(), LogEntry::count()]);

        // Taken away with everything that was said about the line.
        $this->changeRow($change, $line, '-20', '27');
        $this->assertCount(3, $change->lines()->get());
        app(Changes::class)->drop($change, $this->people['estimator'], $change->lines()->firstWhere('what', 'price'));
        $this->assertSame(['volume 5 at 22'], $this->written($change));
        app(Changes::class)->drop($change, $this->people['estimator'], (new ChangeLine)->forceFill(['id' => 999999999]));
        $this->assertSame(['volume 5 at 22'], $this->written($change));
    }

    public function test_a_new_line_and_one_that_comes_back(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Qapı', '2', '150', ['unit' => 'ədəd', 'purchase_price' => '90', 'labor_price' => '10']);
        $this->assertSame([['add 2 at 150'], azn('300'), 'B01, yeni: Qapı'], [$this->written($change), $this->sum($change), $row->load('site')->title()]);
        $this->assertSame(['200.00', 0], array_map(fn ($one) => $one instanceof BigDecimal ? (string) $one : $one, (new ChangeSums($change))->costs()));

        // The same form twice is one line. Put right, it stays the same row, and what the person may not see stays as it was.
        $form = ['estimate_id' => $row->estimate_id, 'site_id' => $row->site_id, 'section' => 'Fasad', 'name' => 'Pəncərə', 'unit' => 'ədəd', 'kind' => 'both', 'quantity' => '3', 'sale_price' => '80', 'form_key' => $this->key()];
        $put = fn (?ChangeLine $about, array $said) => app(Changes::class)->put($change, $this->people['manager'], $about, $said, fn () => null);
        $this->switchTo('manager');
        $this->assertSame([true, false], [$put(null, $form), $put(null, $form)]);
        $this->assertSame([true, false], [$put($row, ['quantity' => '4'] + $row->only(['name', 'unit', 'sale_price'])), $put($row, ['quantity' => '4'])]);
        $this->assertSame([['add 4 at 150', 'add 3 at 80'], '90.0000'], [$this->written($change), $row->refresh()->purchase_price]);
        $this->assertSame(['price' => 'Satış qiymətini yazın.'], $this->refusal(fn () => $put($row, ['sale_price' => null])));
        $this->assertSame(['quantity' => ChangeCheck::NOTHING], $this->refusal(fn () => $put($row, ['quantity' => '0'])));
        $this->assertSame(['section' => 'Bölməni yazın.'], $this->refusal(fn () => $put($row, ['section' => null])));

        // What was taken out before the contract comes back with its volume and its price.
        $gone = $this->line('7', '60', more: ['removed_in' => 2, 'removed_after' => 0]);
        $this->changeRow($change, $gone, '50', '20');
        $this->assertSame(['add 4 at 150', 'add 3 at 80', 'add 50 at 20'], $this->written($change));
        $this->assertSame([$gone->id, 'B01-007 Dam örtüyü'], [($back = $change->lines()->reorder()->latest('id')->first())->estimate_line_id, $back->load('estimateLine.site')->title()]);
    }

    /** Whatever the form says: nothing of another project gets into the request, and a row about a line that is there is no new line. */
    public function test_a_new_line_is_about_this_project_and_nothing_else(): void
    {
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $this->line('2', '100'), '40');
        $foreign = $this->line('1', '100', project: $other = $this->makeProject('Bağça'));
        $extra = ExtraMaterial::forceCreate(['project_id' => $other->id, 'site_id' => $foreign->site_id, 'name' => 'Membran', 'unit' => 'm²', 'reason' => 'x', 'user_id' => $this->people['manager']->id]);
        foreach (['estimate_id' => $foreign->estimate_id, 'site_id' => $foreign->site_id, 'extra_material_id' => $extra->id] as $field => $id) {
            $this->assertThrows(fn () => $this->changeNew($change, 'Qapı', '2', '150', [$field => $id]), ModelNotFoundException::class);
        }
        $this->assertArrayHasKey('project', $this->refusal(fn () => app(Changes::class)->put($change, $this->people['manager'], $change->lines()->sole(), ['name' => 'Qapı', 'quantity' => '1'], fn () => null)));
        $this->assertSame(['volume 40 at 22'], $this->written($change));

        // What was bought already is a material, and the stock counts it in the unit that it was bought in.
        $extra->forceFill(['project_id' => $this->project->id, 'unit' => 'rulon'])->save();
        $this->assertSame(['kind' => 'Bu materialdır, onun növü “İş” ola bilməz.'], $this->refusal(fn () => $this->changeNew($change, 'Membran', '2', '150', ['extra_material_id' => $extra->id, 'kind' => 'work'])));
        $this->assertSame('rulon', $this->changeNew($change, 'Membran', '2', '150', ['extra_material_id' => $extra->id, 'unit' => 'ədəd'])->unit);
    }

    /** Where a request is opened from a report or from a material outside the estimate, its rows are known already: whoever presses the button, the system writes them. */
    public function test_what_is_known_already_is_written_with_the_request(): void
    {
        $this->signed();
        $line = $this->line('1', '100', more: ['sale_price' => '25']);
        $this->approve($this->reported([[$line, '105']]))->assertSessionHasNoErrors();
        $new = ['estimate_id' => $line->estimate_id, 'site_id' => $line->site_id, 'name' => 'Ankraj', 'unit' => 'ədəd', 'kind' => 'material', 'quantity' => '40', 'sale_price' => null];
        $this->switchTo('foreman');
        $form = [...$this->changeForm(['source' => 'line:'.$line->id]), 'site_id' => $line->site_id];
        $open = fn (array $more = []) => app(Changes::class)->open($this->project, $this->people['foreman'], [...$form, ...$more], rows: [[$line, ['quantity' => '5']], [null, $new]]);
        $change = $open();
        $this->assertSame([['volume 5 at 25', 'add 40 at '], azn('125')], [$this->written($change), $this->sum($change)]);
        // What nobody could know yet is asked for before it goes any further.
        $this->assertSame(['B01, yeni: Ankraj. Satış qiymətini yazın.', 'B01, yeni: Ankraj. Bölməni yazın.'], $this->problemsOf($change));
        // Sent twice, or opened by a colleague from the same place, it is one request with the same rows.
        $this->assertSame([$change->id, $change->id, 2], [$open()->id, $open(['form_key' => $this->key()])->id, $change->lines()->count()]);
    }

    // ---- what is not possible

    public function test_less_than_what_is_done_cannot_be_left(): void
    {
        $this->signed();
        $line = $this->line('1', '500', more: ['sale_price' => '25']);
        $this->approve($this->reported([[$line, '180']], daysAgo: 1))->assertSessionHasNoErrors();
        $this->reported([[$line, '30']]);
        $change = $this->changeAsked();
        $this->assertSame(['quantity' => 'Artıq 210 m² görülüb, bundan az ola bilməz.'], $this->refusal(fn () => $this->changeRow($change, $line, '-310')));
        $this->assertSame(['out' => 'Bu mövqe üzrə iş görülüb. Onu çıxarmayın, həcmini azaldın.'], $this->refusal(fn () => $this->changeRow($change, $line, isOut: true)));
        $this->assertSame([], $this->written($change));
        $this->changeRow($change, $line, '-290');
        $this->assertSame(['volume -290 at 25'], $this->written($change));
        $this->assertSame([], $this->problemsOf($change));

        // Another report may come while it waits.
        $this->switchTo('foreman');
        $this->reported([[$line, '5']], who: 'director');
        $this->assertSame(['B01-001 Dam örtüyü. Artıq 215 m² görülüb, bundan az ola bilməz.'], $this->problemsOf($change));
        $this->assertTrue((new ChangeCheck($change->fresh()))->mustRecount());
    }

    public function test_a_line_whose_material_is_used_cannot_be_taken_out(): void
    {
        $this->signed();
        $line = $this->line('1', '100');
        $this->bring($line, '40');
        $this->move($line, 'ver', '10')->assertSessionHasNoErrors();
        $change = $this->changeAsked();
        // What only lies here can go back to the supplier.
        $this->changeRow($change, $line, isOut: true);
        $this->useOnSite($line, '10');
        $this->assertSame(['B01-001 Dam örtüyü. Bu mövqe üzrə iş görülüb. Onu çıxarmayın, həcmini azaldın.'], array_slice($this->problemsOf($change), 0, 1));
        $this->assertSame(['out' => ChangeCheck::WORKED], $this->refusal(fn () => $this->changeRow($this->changeAsked(), $line, isOut: true)));
    }

    public function test_only_while_it_is_counted_and_only_by_those_who_count(): void
    {
        $this->signed();
        $line = $this->line('1', '100');
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->assertArrayHasKey('project', $this->refusal(fn () => $this->changeRow($change, $line, '50', who: 'foreman')));
        $change->forceFill(['status' => 'deciding'])->save();
        foreach (['changeRow' => [$change, $line, '50'], 'changeNew' => [$change, 'Qapı', '1', '5'], 'changeDays' => [$change, 3]] as $action => $said) {
            $this->assertSame(['project' => 'Dəyişiklik № 1, vəziyyəti: “Şirkət rəhbərinin qərarı”. Bunu indi etmək olmaz.'], $this->refusal(fn () => $this->{$action}(...$said)), $action);
        }
        $this->assertSame(['volume 40 at 22'], $this->written($change));
        $this->assertArrayHasKey('project', $this->refusal(fn () => app(Changes::class)->setAmount($change, $this->people['manager'], '5', 'x', fn () => null)));
        $this->assertArrayHasKey('project', $this->refusal(fn () => app(Changes::class)->drop($change, $this->people['manager'], $change->lines()->sole())));
    }

    // ---- sums

    public function test_another_sum_than_that_of_the_rows_needs_a_reason_and_goes_with_other_rows(): void
    {
        $this->signed(['amount' => '190000']);
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $this->assertSame(azn('1000'), $this->sum($change));
        $set = fn (?string $amount, ?string $reason = null) => app(Changes::class)->setAmount($change->refresh(), $this->people['manager'], $amount, $reason, fn () => null);
        $this->switchTo('manager');
        $this->assertSame(['amount_reason' => 'Məbləğ niyə mövqelərin cəmindən fərqlidir? Səbəbini yazın.'], $this->refusal(fn () => $set('950')));
        $this->assertSame([true, false], [$set('950', 'Müqavilədə 5% endirim var'), $set('950.00', 'Müqavilədə 5% endirim var')]);
        $this->assertSame([azn('950'), azn('1000')], [$this->sum($change), azn(ChangeSums::rows($change->lines))]);
        // Just what the rows say is no other sum.
        $this->assertTrue($set('1000', 'x'));
        $this->assertSame([null, null], [$change->refresh()->amount, $change->amount_reason]);
        // Nothing for the customer to pay is a sum too.
        $set('0', 'Səhv bizdədir');
        $this->assertSame([false, true], [(new ChangeSums($change->refresh()))->isEmpty(), (new ChangeSums($change))->isAgreed()]);
        // It was about other rows.
        $this->changeRow($change, $line, '60');
        $this->assertSame([azn('1500'), null], [$this->sum($change), $change->amount_reason]);
        $set('1400', 'Endirim');
        app(Changes::class)->drop($change, $this->people['manager'], $change->lines()->sole());
        $this->assertSame([azn('0'), null], [$this->sum($change), $change->refresh()->amount]);
    }

    public function test_a_line_without_a_sale_price_asks_for_the_sum(): void
    {
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $this->line('1', '100', more: ['sale_price' => null]), '40');
        $this->assertSame([1, ['B01-001 Dam örtüyü. Bu mövqenin satış qiyməti məlum deyil. Müqavilənin fərqini yazın.']], [(new ChangeSums($change))->unpriced(), $this->problemsOf($change)]);
        app(Changes::class)->setAmount($change, $this->people['manager'], '900', 'Sifarişçi ilə razılaşma', fn () => null);
        $this->assertSame([azn('900'), []], [$this->sum($change), $this->problemsOf($change)]);
    }

    public function test_the_cost_is_that_of_today_and_what_is_not_known_is_no_zero(): void
    {
        $this->signed();
        $costs = function (Change $change): string {
            [$sum, $unknown] = (new ChangeSums($change->fresh()))->costs();

            return azn($sum)." {$unknown}";
        };
        $line = $this->line('1', '500', more: ['purchase_price' => '12', 'labor_price' => '6']);
        $change = $this->changeRow($this->changeAsked(), $line, '40', '25');
        // What goes on at another price costs what its line costs.
        $this->assertSame(azn('720').' 0', $costs($change));
        $line->forceFill(['purchase_price' => '14'])->save();
        $this->assertSame(azn('800').' 0', $costs($change));
        // Another price alone costs nothing more, and nobody buys anything for a work.
        $this->assertSame(azn('0').' 0', $costs($this->changeRow($this->changeAsked(), $line, null, '30')));
        $this->assertSame(azn('100').' 0', $costs($this->changeRow($this->changeAsked(), $this->line('2', '50', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '10']), '10')));
        // One price of a new line is missing.
        $this->changeNew($change, 'Qapı', '2', '150', ['purchase_price' => '90']);
        $this->assertSame(azn('800').' 1', $costs($change));
    }

    /** 500 m² at 12 + 5. 150 are used, 150 lie here, 100 are on their way, and only 200 are needed from now on. */
    public function test_what_is_bought_too_much_is_named_and_has_to_be_answered(): void
    {
        $this->signed();
        $line = $this->line('1', '500');
        $this->bring($line, '300');
        $this->move($line, 'ver', '150')->assertSessionHasNoErrors();
        $this->useOnSite($line, '150');
        $this->ordered($line, '100');
        $change = $this->changeRow($this->changeAsked(), $line, '-300');
        [$check, $costs] = [new ChangeCheck($change), (new ChangeSums($change))->costs()];
        $this->assertSame([azn('-5100'), 0], [azn($costs[0]), $costs[1]]);
        [$left] = $check->surplus();
        $this->assertSame([$line->id, '200', azn('2400')], [$left->item->id, qty($left->quantity), azn($left->money)]);
        $this->assertSame(['Artıq qalan material nə olacaq? Cavabı yazın.'], $this->problemsOf($change));
        app(Changes::class)->setSurplus($change, $this->people['manager'], 'Təchizatçıya qaytarılacaq');
        $this->assertSame([], $this->problemsOf($change));
        // Once the request is in force, it is what is still too much today.
        $inForce = $this->changeInForce($this->line('3', '100', more: ['name' => 'Kərpic']), '-10');
        $this->assertSame([], (new ChangeCheck($inForce))->surplus());
        $this->bring($brick = $inForce->lines()->sole()->estimateLine()->with(['site', 'estimate'])->sole(), '95');
        $this->assertSame(['5'], array_map(fn (object $one) => qty($one->quantity), (new ChangeCheck($inForce->fresh()))->surplus()));
        $this->assertNumbers(['-5'], [$this->need($brick)->toBuy()]);

        // The price is not known: how much it is worth is not either.
        $line->forceFill(['purchase_price' => null])->save();
        $this->assertNull((new ChangeCheck($change->fresh()))->surplus()[0]->money);
        // With more of it nothing becomes too much, whatever was too much before.
        $over = $this->line('2', '100');
        $this->bring($over, '130');
        $this->assertSame([], (new ChangeCheck($this->changeRow($this->changeAsked(), $over, '10')))->surplus());
        // And a part at another price is the same heap.
        $this->approve($this->reported([[$over, '20']]))->assertSessionHasNoErrors();
        $this->assertSame([], (new ChangeCheck($this->changeRow($this->changeAsked(), $over, null, '25')))->surplus());
        $left = (new ChangeCheck($this->changeRow($this->changeAsked(), $over, '-10', '25')))->surplus();
        $this->assertSame(['40'], array_map(fn (object $one) => qty($one->quantity), $left));
    }

    public function test_what_was_bought_outside_the_estimate_is_covered_by_the_new_line(): void
    {
        $this->signed();
        $extra = $this->extra('Ankraj', '130');
        $change = $this->changeAsked();
        $row = $this->changeNew($change, 'Ankraj', '100', '3', ['unit' => 'ədəd', 'extra_material_id' => $extra->id, 'purchase_price' => '2']);
        [$left] = (new ChangeCheck($change))->surplus();
        $this->assertSame([$extra->id, '30', azn('60')], [$left->item->id, qty($left->quantity), azn($left->money)]);
        app(Changes::class)->put($change, $this->people['estimator'], $row, ['quantity' => '130'], fn () => null);
        $this->assertSame([], (new ChangeCheck($change->fresh()))->surplus());
        // In force it is the same question, asked of today.
        app(Changes::class)->put($change->refresh(), $this->people['estimator'], $row, ['quantity' => '100'], fn () => null);
        app(Changes::class)->setSurplus($change, $this->people['estimator'], 'Anbarda qalacaq');
        $this->changeApproved($change);
        [$left] = (new ChangeCheck($change->fresh()))->surplus();
        $this->assertSame([$row->refresh()->estimate_line_id, '30', azn('60')], [$left->item->id, qty($left->quantity), azn($left->money)]);
        // It cannot become two lines.
        $change = $this->changeAsked();
        $this->changeNew($change, 'Ankraj 2', '5', '3', ['extra_material_id' => $extra->id]);
        $this->assertSame(['name' => 'Bu material bu sorğuda artıq var. Həcmini və qiymətini orada düzəldin.'], $this->refusal(fn () => $this->changeNew($change, 'Ankraj', '5', '3', ['extra_material_id' => $extra->id])));
        $this->assertSame(1, $change->lines()->count());
        // A material that a request speaks of does not vanish with the draft that has brought it.
        $extra->dropIfUnused();
        $this->assertModelExists($extra);
    }

    /** Bought and here, although the estimate does not have it. */
    private function extra(string $name, string $quantity): ExtraMaterial
    {
        $line = $this->ask($this->line('90', '1'), '1', ['movqe' => null, 'esas' => 'yox', 'name' => $name, 'unit' => 'ədəd', 'site_id' => $this->project->sites()->where('code', 'B01')->value('id'), 'extra_reason' => 'Sifarişçi istəyib', 'quantity' => $quantity]);
        $extra = ExtraMaterial::where('name', $name)->sole();
        $this->switchTo('storekeeper')->bring($extra, $quantity);

        return $extra;
    }

    /** What went to another building is needed there, and what is put aside is still in the store: neither of them is counted twice. */
    public function test_what_was_given_away_and_what_is_put_aside_is_too_much_once(): void
    {
        $this->signed();
        [$here, $there] = [$this->line('1', '100'), $this->line('1', '50', 'B02')];
        $this->bring($here, '100');
        $this->give($here, $there, '30');
        $left = fn (Change $change) => array_map(fn (object $one) => [$one->item->code(), qty($one->quantity)], (new ChangeCheck($change->fresh()))->surplus());
        // 70 are left of the 100, and 50 are needed. The other building has 30 for its 50, and with 20 less it has just enough.
        $change = $this->changeRow($this->changeAsked(), $here, '-50');
        $this->assertSame([['B01-001', '20']], $left($change));
        $this->changeRow($change, $there, '-20');
        $this->assertSame([['B01-001', '20']], $left($change));
        $this->changeRow($change, $there, '-25');
        $this->assertSame([['B01-001', '20'], ['B02-001', '5']], $left($change));

        // General material, some of it put aside for one building and some of it handed out there.
        $cement = $this->line('1', '100', 'UM', ['name' => 'Sement', 'unit' => 'kisə', 'kind' => 'material']);
        $this->project = $this->project->fresh();
        $this->bring($cement, '80');
        $this->switchTo('storekeeper')->post(route('stock.reserve', [$this->project->id, $cement->ref()]), ['kept' => ['company' => [$here->site_id => '40']], 'reason' => 'Hörgü başlayır', 'form_key' => $this->key(), 'version' => $this->versionOf(route('stock.reserve', [$this->project->id, $cement->ref()]))])->assertSessionHasNoErrors();
        $this->move($cement, 'ver', '10', ['for_site_id' => $here->site_id])->assertSessionHasNoErrors();
        $change = $this->changeRow($this->changeAsked(), $cement, '-30');
        $this->assertSame([['UM-001', '10']], $left($change));
    }

    // ---- the page

    /** The row of this code in the table of the request, in the words of the page. */
    private function rowOf(Change $change, string $code, string $who, array $query = []): string
    {
        $page = $this->switchTo($who)->get(route('changes.show', [$change->id, ...$query]))->assertOk()->getContent();
        preg_match('~<section id="movqeler">.*?<tbody>(.*?)</tbody>~s', $page, $table);
        preg_match_all('~<tr>(.*?)</tr>~s', $table[1] ?? '', $rows);
        $texts = array_map(fn (string $row) => $this->said($row), $rows[1]);

        return Arr::first($texts, fn (string $text) => str_starts_with($text, $code)) ?? $this->fail("{$code} is not in the table: ".implode("\n", $texts));
    }

    /** What the contract had, what there is now and what there will be, and later what it was before and after this request. */
    public function test_a_line_stands_there_in_three_columns(): void
    {
        $line = $this->line('1', '100', more: ['purchase_price' => '12', 'labor_price' => '6']);
        $this->signed(['amount' => '2200', 'difference_reason' => null]);
        $first = $this->changeInForce($line, '40');
        $change = $this->changeRow($this->changeAsked(), $line, '10', '25');
        $part = 'B01, yeni Dam örtüyü B01-001 mövqeyinin davamı, başqa qiymətlə yoxdur yoxdur 10 m² 25,00 AZN +10 m² +250,00 AZN';
        $this->assertSame("{$part} Dəyiş", $this->rowOf($change, 'B01, yeni', 'estimator'));
        $this->changeRow($change, $line, '10');
        $row = 'B01-001 Dam örtüyü 100 m² 22,00 AZN 140 m² 22,00 AZN 150 m² 22,00 AZN +10 m² +220,00 AZN';
        $this->assertSame("{$row} Dəyiş", $this->rowOf($change, 'B01-001', 'estimator'));
        // Only those who count can change it, and only the director knows what it costs.
        $this->assertSame("{$row} maya dəyəri +180,00 AZN Dəyiş", $this->rowOf($change, 'B01-001', 'director'));
        $this->assertSame($row, $this->rowOf($change, 'B01-001', 'finance'));
        $this->assertSame('B01-001 Dam örtüyü 100 m² 140 m² 150 m² +10 m²', $this->rowOf($change, 'B01-001', 'foreman'));

        // What is in force remembers its own two numbers, whatever comes later.
        $this->changeApproved($change);
        $this->changeInForce($line->refresh(), '-50');
        $before = 'B01-001 Dam örtüyü 100 m² 22,00 AZN 100 m² 22,00 AZN 140 m² 22,00 AZN +40 m² +880,00 AZN';
        $this->assertSame($before, $this->rowOf($first, 'B01-001', 'manager'));
        $this->assertSame($row, $this->rowOf($change, 'B01-001', 'manager'));
        $this->switchTo('manager')->get(route('changes.show', $change->id))->assertSeeInOrder(['Müqavilədə', 'Əvvəl', 'Oldu', 'Fərq']);
        // Of what came to nothing only the difference is known.
        $dropped = $this->changeRow($this->changeAsked(), $line->refresh(), '5');
        $this->changesBy('director')->refuse($dropped, $this->people['director'], 'Lazım deyil');
        $this->assertSame('B01-001 Dam örtüyü +5 m² +110,00 AZN', $this->rowOf($dropped, 'B01-001', 'manager'));
    }

    /** As long as it is only asked for, a line "goes" and "comes back". Afterwards it has done so. */
    public function test_a_line_that_goes_or_comes_back_is_told_in_the_right_tense(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $rows = [];
        foreach ([fn (Change $change) => $this->changeRow($change, $line->refresh(), isOut: true), fn (Change $change) => $this->changeRow($change, $line->refresh(), '30', '22')] as $write) {
            $change = $write($this->changeAsked());
            $rows[] = $this->rowOf($change, 'B01-001', 'foreman');
            $this->changeApproved($change);
            $rows[] = $this->rowOf($change, 'B01-001', 'foreman');
        }
        $this->assertSame([
            'B01-001 Dam örtüyü smetadan çıxır 100 m² 100 m² çıxır -100 m²', 'B01-001 Dam örtüyü smetadan çıxıb 100 m² 100 m² çıxıb -100 m²',
            'B01-001 Dam örtüyü smetaya qayıdır 100 m² yoxdur 30 m² +30 m²', 'B01-001 Dam örtüyü smetaya qayıdıb 100 m² yoxdur 30 m² +30 m²',
        ], $rows);
    }

    /** The estimate came later than the contract, and there is no version that was signed: it is what stood there before the first change. */
    public function test_an_estimate_that_came_after_the_contract_was_agreed_to_as_it_was_before_the_first_change(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $line->estimate->forceFill(['agreed_version' => null])->save();
        $this->changeInForce($line, '40');
        $this->changeInForce($line->refresh(), '5');
        $change = $this->changeRow($this->changeAsked(), $line->refresh(), '1');
        $this->assertStringContainsString('100 m² 22,00 AZN 145 m² 22,00 AZN 146 m²', $this->rowOf($change, 'B01-001', 'manager'));
    }

    public function test_a_long_request_is_read_page_by_page(): void
    {
        for ($i = 1; $i <= 53; $i++) {
            $this->line((string) $i, '10', more: ['name' => "İş növü {$i}"]);
        }
        $this->signed();
        $change = $this->changeAsked();
        foreach (EstimateLine::with(['site', 'estimate'])->orderByDesc('position')->get() as $line) {
            $this->changeRow($change, $line, '1');
        }
        // In the order of the estimate, whatever was written first.
        $page = $this->switchTo('estimator')->get($url = route('changes.show', $change->id))->assertSee('B01-001')->assertSee('B01-050')->assertDontSee('B01-051')->assertSee("{$url}?sehife=2#movqeler");
        $this->assertSame(50, substr_count($page->getContent(), 'aria-label="İş növü'));
        $this->get("{$url}?sehife=2")->assertSee('B01-053')->assertDontSee('B01-050');
        // Whoever puts a line right comes back to the page on which it stands.
        $line = EstimateLine::where('seq', '52')->sole();
        $form = route('changes.line', [$change->id, 'movqe' => $line->id]);
        $this->post($form, ['way' => 'more', 'quantity' => '3', 'version' => $this->versionOf($form)])->assertSessionHasNoErrors()->assertRedirect("{$url}?sehife=2#movqeler");
        $this->get("{$url}?sehife=2")->assertSee('B01-052 sorğuya yazıldı. Smeta yalnız təsdiqdən sonra dəyişəcək.');
    }

    // ---- the page: another sum

    /** Presses the button of the form that opens under the sum. */
    private function typeSum(Change $change, array $typed, string $who = 'manager', ?string $seen = null): TestResponse
    {
        return $this->switchTo($who)->from($url = route('changes.show', $change->id))->post(route('changes.amount', $change->id), ['version' => $seen ?? $this->versionOf($url), ...$typed]);
    }

    public function test_the_other_sum_is_typed_under_the_sum_of_the_contract(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->signed(['amount' => '190000']);
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $url = route('changes.show', $change->id);
        $this->switchTo('manager')->get($url)->assertSee('Məbləği dəyiş')->assertSee('Mövqelərin cəmi qədər: +'.azn('1000').' AZN')->assertSee('value="rows" required checked', false);

        $this->typeSum($change, ['way' => 'more', 'amount' => '950', 'amount_reason' => 'Müqavilədə 5% endirim var'])->assertSessionHasNoErrors()->assertRedirect("{$url}#mebleg");
        $page = $this->get($url)->assertSee('Məbləğ yazıldı.');
        $this->assertStringContainsString('190 000,00 AZN 190 950,00 AZN +950,00 AZN', $this->said($page));
        // Both of them stay to be seen.
        $this->assertStringContainsString('Mövqelərin cəmi +1 000,00 AZN-dir. Fərqin səbəbi: Müqavilədə 5% endirim var', $this->said($page));
        $page->assertSee('value="more" required checked', false)->assertSee('name="amount" value="950"', false);
        $this->typeSum($change, ['way' => 'more', 'amount' => '950,00', 'amount_reason' => 'Müqavilədə 5% endirim var'])->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu məbləğ artıq belədir, heç nə dəyişmədi.');

        // Less for the customer, and nothing at all: both are sums.
        $this->typeSum($change, ['way' => 'less', 'amount' => '500', 'amount_reason' => 'Endirim'])->assertSessionHasNoErrors();
        $this->assertSame('-500.00', $change->refresh()->amount);
        $this->typeSum($change, ['way' => 'same', 'amount' => '', 'amount_reason' => 'Səhv bizdədir'])->assertSessionHasNoErrors();
        $this->assertSame('0.00', $change->refresh()->amount);
        $this->switchTo('manager')->get($url)->assertSee('value="same" required checked', false);
        // Back to what the rows say. The number that the form itself has put into the box does not matter then.
        $this->typeSum($change, ['way' => 'more', 'amount' => '950', 'amount_reason' => 'Endirim'])->assertSessionHasNoErrors();
        $this->typeSum($change, ['way' => 'rows', 'amount' => '950', 'amount_reason' => 'Endirim'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame([null, null], [$change->refresh()->amount, $change->amount_reason]);
    }

    public function test_the_form_of_the_sum_says_what_is_missing_and_keeps_what_was_typed(): void
    {
        $line = $this->line('1', '100');
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $url = route('changes.show', $change->id);
        foreach ([
            [['amount' => '5'], ['way' => 'Müqavilənin məbləği necə dəyişir? Seçin.']],
            [['way' => 'more'], ['amount' => 'Nə qədər? Məbləği yazın.']],
            [['way' => 'more', 'amount' => 'min'], ['amount' => 'Rəqəm yazın. Məsələn: 12,5']],
            [['way' => 'more', 'amount' => '1,555'], ['amount' => 'Vergüldən sonra ən çox 2 rəqəm yazın.']],
            [['way' => 'less', 'amount' => '0'], ['amount' => 'Sıfırdan böyük rəqəm yazın.']],
            [['way' => 'same', 'amount' => '5'], ['amount' => 'Məbləğ dəyişmirsə, bu xananı boşaldın. Dəyişirsə, “Artır” və ya “Azalır” seçin.']],
            // This choice is ticked from the beginning and easily overlooked.
            [['way' => 'rows', 'amount' => '900', 'amount_reason' => 'On faiz endirim'], ['amount' => 'Yuxarıda mövqelərin cəmi seçilib. Başqa məbləğ lazımdırsa, “Artır” və ya “Azalır” seçin, yoxsa bu xananı boşaldın.']],
            [['way' => 'more', 'amount' => '900'], ['amount_reason' => 'Məbləğ niyə mövqelərin cəmindən fərqlidir? Səbəbini yazın.']],
            [['way' => 'more', 'amount' => '900', 'amount_reason' => str_repeat('a', 301)], ['amount_reason']],
        ] as [$typed, $wrong]) {
            $this->typeSum($change, $typed)->assertRedirect("{$url}#mebleg")->assertSessionHasErrorsIn('mebleg', $wrong);
        }
        // The form comes back open, with the words at the box and with everything that was typed.
        $page = $this->typeSum($change, ['way' => 'more', 'amount' => '900', 'amount_reason' => ''])->assertRedirect();
        $page = $this->get($url)->assertSee('name="amount" value="900"', false)->assertSee('value="more" required checked', false);
        $this->assertMatchesRegularExpression('~<details class="more wideopen"\s+open\s*><summary class="btn quiet">Məbləği dəyiş~u', $page->getContent());
        $this->assertNull($change->refresh()->amount);
        // Those who do not count have no such form, and the address refuses them.
        $this->switchTo('finance')->get($url)->assertDontSee('Məbləği dəyiş');
        $this->post(route('changes.amount', $change->id), ['way' => 'less', 'amount' => '5'])->assertForbidden();
        // What the director reads does not change any more.
        $this->changeForwarded($change);
        $this->switchTo('director')->get($url)->assertDontSee('Məbləği dəyiş');
        // Whoever was writing it meanwhile reads what is not saved, for instance to tell it to the director.
        $this->post(route('changes.amount', $change->id), ['way' => 'less', 'amount' => '900', 'amount_reason' => 'On faiz endirim'])->assertRedirect($url)
            ->assertSessionHas('warning', fn (string $text) => str_ends_with($text, 'Yazdığınız məbləğ saxlanılmadı: -900 AZN, “On faiz endirim”.'));
    }

    /** A discount needs no line at all. */
    public function test_a_sum_without_any_line(): void
    {
        $this->signed();
        $change = $this->changeAsked();
        $url = route('changes.show', $change->id);
        $this->switchTo('estimator')->get($url)->assertSee('Yalnız məbləğ dəyişir')->assertDontSee('Mövqelərin cəmi qədər')->assertDontSee('<section id="mebleg"', false)->assertDontSee('value="same"', false);
        $this->typeSum($change, ['way' => 'less', 'amount' => '1500', 'amount_reason' => ''], 'estimator')->assertRedirect("{$url}#mebleg");
        // The mistake is shown where the address leads to.
        $this->assertMatchesRegularExpression('~<details class="more wideopen"\s+id="mebleg"\s+open~', $this->get($url)->assertSee('Məbləğ niyə dəyişir? Səbəbini yazın.')->getContent());
        $this->typeSum($change, ['way' => 'less', 'amount' => '1500', 'amount_reason' => 'Razılaşdırılmış endirim'], 'estimator')->assertSessionHasNoErrors();
        $this->assertStringContainsString('200 000,00 AZN 198 500,00 AZN -1 500,00 AZN', $this->said($page = $this->get($url)->assertSee('Mövqe əlavə et')));
        $this->assertStringContainsString('Fərqin səbəbi: Razılaşdırılmış endirim', $this->said($page));
        $page->assertDontSee('Mövqelərin cəmi');
        // No discount after all.
        $this->typeSum($change, ['way' => 'same', 'amount' => '', 'amount_reason' => ''], 'estimator')->assertSessionHasNoErrors();
        $this->get($url)->assertSee('Məbləğ yazıldı.')->assertSee('Yalnız məbləğ dəyişir');
        $this->assertTrue((new ChangeSums($change->refresh()))->isEmpty());
    }

    public function test_a_line_without_a_price_leads_to_the_form_of_the_sum(): void
    {
        $line = $this->line('1', '100', more: ['sale_price' => null]);
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $url = route('changes.show', $change->id);
        $page = $this->switchTo('estimator')->get($url)->assertSee('<a href="'.$url.'#mebleg">B01-001 Dam örtüyü. Bu mövqenin satış qiyməti məlum deyil. Müqavilənin fərqini yazın.</a>', false)->assertDontSee('Mövqelərin cəmi qədər');
        $this->assertStringContainsString('məlum deyil natamam', $this->said($page));
        // The page where it would be sent to the customer has the same list, and leads to the same form.
        $check = new ChangeCheck($change);
        $this->assertStringContainsString('<a href="'.$url.'#mebleg">', view('changes.problems', ['check' => $check, 'sums' => $check->sums])->render());
        $this->assertStringContainsString('100 m² qiymət məlum deyil 100 m² qiymət məlum deyil 140 m² qiymət məlum deyil +40 m² məbləğ məlum deyil', $this->rowOf($change, 'B01-001', 'estimator'));
        $this->typeSum($change, ['way' => 'more', 'amount' => '900', 'amount_reason' => 'Sifarişçi ilə razılaşma'], 'estimator')->assertSessionHasNoErrors();
        $this->assertStringContainsString('Mövqelərin cəmi 0,00 AZN-dir, amma 1 mövqenin satış qiyməti məlum deyil. Fərqin səbəbi', $this->said($this->get($url)));
    }

    /** The typed sum was about the rows that the person has seen. */
    public function test_the_sum_and_the_rows_are_written_by_two_people(): void
    {
        [$line, $other] = [$this->line('1', '100'), $this->line('2', '100')];
        $this->signed();
        $change = $this->changeRow($this->changeAsked(), $line, '40');
        $url = route('changes.show', $change->id);
        $seen = $this->switchTo('manager')->versionOf($url);
        $this->changeRow($change, $other, '10');
        $this->typeSum($change, ['way' => 'more', 'amount' => '800', 'amount_reason' => 'Endirim'], seen: $seen)->assertRedirect("{$url}#mebleg");
        $page = $this->get($url)->assertSee('Siz yazarkən bu sorğunun mövqeləri və ya məbləği dəyişib. Yuxarıdakı rəqəmlərə baxın və yenidən saxlayın.')->assertSee('name="amount" value="800"', false)->assertSee('value="Endirim"', false);
        $this->assertNull($change->refresh()->amount);
        // A mistake in a box does not make the old page new.
        $this->typeSum($change, ['way' => 'more', 'amount' => '', 'amount_reason' => 'Endirim'], seen: $seen);
        $this->assertSame($seen, $this->versionOf($url));
        $this->typeSum($change, ['way' => 'more', 'amount' => '800', 'amount_reason' => 'Endirim'])->assertSessionHasNoErrors();

        // Another row, and the typed sum is gone. The person who writes it is told.
        $form = route('changes.line', [$change->id, 'movqe' => $line->id]);
        $this->switchTo('estimator')->post($form, ['way' => 'more', 'quantity' => '41', 'version' => $this->versionOf($form)])->assertSessionHas('warning', 'Əvvəl əl ilə yazılan məbləğ ('.azn('800').' AZN) silindi: o, əvvəlki mövqelərə aid idi. Lazımdırsa, onu yenidən yazın.')->assertSessionHas('success');
        $this->assertNull($change->refresh()->amount);
        $this->typeSum($change, ['way' => 'more', 'amount' => '800', 'amount_reason' => 'Endirim']);
        $this->switchTo('estimator')->delete(route('changes.line.drop', [$change->id, $change->lines()->first()->id]))->assertSessionHas(['success', 'warning']);
    }

    // ---- the page: what is bought too much

    public function test_the_page_asks_what_becomes_of_the_material_that_nobody_needs_then(): void
    {
        $line = $this->line('1', '500');
        $this->signed();
        $this->bring($line, '300');
        $this->move($line, 'ver', '150')->assertSessionHasNoErrors();
        $this->useOnSite($line, '150');
        $this->ordered($line, '100');
        $change = $this->changeRow($this->changeAsked(), $line, '-300');
        $url = route('changes.show', $change->id);

        $part = function (string $who) use ($url): string {
            preg_match('~<section id="artiq">(.*?)</section>~s', $this->switchTo($who)->get($url)->assertOk()->getContent(), $found);

            return $this->said($found[1] ?? '');
        };
        // How much, and for those who see the costs what it is worth.
        $this->assertStringContainsString('B01-001 Dam örtüyü Smeta S-1, Dam işləri Alış qiyməti ilə 2 400,00 AZN 200 m²', $part('director'));
        $this->assertStringContainsString('-5 100,00 AZN', $this->said($this->get($url)));
        foreach (['estimator', 'manager', 'foreman', 'finance'] as $who) {
            $this->assertStringContainsString('B01-001 Dam örtüyü Smeta S-1, Dam işləri 200 m²', $said = $part($who));
            $this->assertSame([false, in_array($who, ['estimator', 'manager'], true)], [str_contains($said, 'AZN'), str_contains($said, 'Artıq qalan material nə olacaq?')], $who);
        }
        $this->switchTo('estimator')->get($url)->assertSee('<a href="'.$url.'#artiq">Artıq qalan material nə olacaq? Cavabı yazın.</a>', false)->assertSee(route('stock.item', [$this->project->id, $line->ref()]));

        $answer = fn (string $text, ?string $seen = null, string $who = 'estimator') => $this->switchTo($who)->from($url)->post(route('changes.surplus', $change->id), ['surplus' => $text, 'version' => $seen ?? $this->form($url, 'artiq')]);
        $answer('')->assertRedirect("{$url}#artiq")->assertSessionHasErrorsIn('artiq', ['surplus' => 'Bu material nə olacaq? Cavabı yazın.']);
        $seen = $this->form($url, 'artiq');
        $answer('Təchizatçıya qaytarılacaq')->assertSessionHasNoErrors()->assertRedirect("{$url}#artiq")->assertSessionHas('success', 'Cavab yazıldı.');
        $answer('Təchizatçıya qaytarılacaq', $seen)->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu cavab artıq yazılıb.');
        // Somebody else answers from an old page: both answers are to be seen, and nothing is written over.
        $answer('Anbarda qalacaq', $seen, 'manager')->assertRedirect("{$url}#artiq");
        $this->get($url)->assertSee('Siz yazarkən başqa əməkdaş belə cavab yazıb: “Təchizatçıya qaytarılacaq”.')->assertSee('>Anbarda qalacaq</textarea>', false);
        $this->assertSame('Təchizatçıya qaytarılacaq', $change->refresh()->surplus);
        $this->assertStringContainsString('Nə olacaq: Təchizatçıya qaytarılacaq', $part('foreman'));

        // It can be put right as long as nothing is decided, and those who do not count have nothing to say here.
        $this->changeForwarded($change);
        $answer('Yarısı B02-yə veriləcək', who: 'manager')->assertSessionHasNoErrors();
        $this->switchTo('foreman')->post(route('changes.surplus', $change->id), ['surplus' => 'Mənə'])->assertForbidden();
        $this->changeApproved($change);
        $this->assertStringContainsString('Yarısı B02-yə veriləcək', $part('manager'));
        $answer('Gec', who: 'manager');
        $this->assertSame('Yarısı B02-yə veriləcək', $change->refresh()->surplus);
    }

    /** The mark in the form that stands in this part of the page. */
    private function form(string $url, string $part): string
    {
        preg_match('~<section id="'.$part.'">.*?name="version" value="(\w+)"~s', $this->get($url)->getContent(), $found);

        return $found[1] ?? '';
    }

    /** A page may name thousands of rows, but it asks the database no more for them. */
    public function test_the_page_asks_no_more_of_a_long_request(): void
    {
        foreach (range(1, 30) as $i) {
            $this->line((string) $i, '100', $i % 2 ? 'B01' : 'B02', ['name' => "İş növü {$i}"]);
        }
        $this->signed();
        $lines = EstimateLine::with(['site', 'estimate'])->orderBy('id')->get();
        foreach ($lines->take(26) as $line) {
            $this->bring($line, '60');
        }
        $change = $this->changeAsked();
        $add = fn (int $from, int $count) => $lines->slice($from, $count)->each(fn (EstimateLine $line) => $this->changeRow($change, $line, $line->id % 3 ? '-50' : '5', $line->id % 2 ? '30' : null));
        $asked = function (string $who) use ($change): int {
            $this->switchTo($who);
            $count = 0;
            DB::listen(function () use (&$count): void {
                $count++;
            });
            $this->get(route('changes.show', $change->id))->assertOk();

            return $count;
        };
        $add(0, 4);
        // The first look also marks the news about it as read.
        array_map($asked, ['director', 'foreman']);
        $few = array_map($asked, ['director', 'foreman']);
        $add(4, 24);
        $this->assertSame($few, array_map($asked, ['director', 'foreman']));
    }

    // ---- many requests at once

    /** One question to the database for a whole list, and to the last qəpik what one request says of itself. */
    public function test_many_requests_are_added_up_as_each_of_them_alone(): void
    {
        $this->signed();
        mt_srand(22);
        $any = fn (int $most) => (string) BigDecimal::ofUnscaledValue(mt_rand(1, $most * 10000), 4);
        $estimate = $this->line('1', '100')->estimate;
        $changes = [];
        foreach (range(1, 20) as $number) {
            $changes[] = $change = $this->changeAsked();
            foreach (range(1, 25) as $position) {
                $what = ['volume', 'price', 'add', 'remove'][mt_rand(0, 3)];
                $quantity = $what === 'remove' || $what === 'volume' && mt_rand(0, 1) ? '-'.$any(5000) : $any(5000);
                $change->lines()->create(['estimate_id' => $estimate->id, 'what' => $what, 'quantity' => $quantity, 'unit' => 'm²', 'sale_price' => mt_rand(0, 9) ? $any(300) : null, 'was_price' => $what === 'price' ? $any(300) : null, 'site_id' => $change->site_id, 'name' => 'x', 'kind' => 'both']);
            }
        }
        $sums = ChangeSums::lines(array_column($changes, 'id'));
        foreach ($changes as $change) {
            $this->assertSame((string) $this->alone($change), (string) $sums[$change->id], "№ {$change->number}");
        }
        $changes[0]->forceFill(['amount' => '-12.5'])->save();
        $changes[1]->lines()->delete();
        $amounts = ChangeSums::amounts($changes);
        $this->assertSame(['-12.50', '0.00', (string) $sums[$changes[2]->id]], array_map(fn (int $index) => (string) $amounts[$changes[$index]->id], [0, 1, 2]));
        $this->assertSame([], ChangeSums::lines([]));
    }

    /** Counted by hand, row by row. A price that nobody knows counts for nothing here. */
    private function alone(Change $change): BigDecimal
    {
        $money = fn (string $quantity, ?string $price) => $price === null ? null : BigDecimal::of($quantity)->multipliedBy($price)->toScale(2, RoundingMode::HalfUp);

        return $change->lines()->get()->reduce(function (BigDecimal $sum, ChangeLine $row) use ($money) {
            [$new, $was] = [$money($row->quantity, $row->sale_price), $row->what === 'price' ? $money($row->quantity, $row->was_price) : BigDecimal::zero()];

            // The list has no request in which a price is missing and the sum was not typed: it is of no use there, but it must not fail.
            return $sum->plus($new ?? 0)->minus($was);
        }, BigDecimal::zero()->toScale(2));
    }
}
