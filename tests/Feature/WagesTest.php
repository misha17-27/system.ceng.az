<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Accrual;
use App\Models\Deal;
use App\Models\Expense;
use App\Models\InvoiceLine;
use App\Models\InvoiceLineLabour;
use App\Models\LogEntry;
use App\Models\MoneyOperation;
use App\Models\MontageAnswer;
use App\Models\Project;
use App\Support\Labour\Accruing;
use App\Support\Labour\Deals;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Money\Wages;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** What masters have earned and been paid, what of it is in the cost, and when some of it is not known yet. */
class WagesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 10:00');
        $this->buildProject();
        $this->bank = $this->account();
    }

    private function pay(Deal $deal, string $amount)
    {
        return $this->payPerformer($deal, $this->bank, $amount, isConfirmed: true);
    }

    /** "Qiymətə montaj da daxildir": how much of the price it is, how much was installed, and which work it is. Null: nobody knows, zero: there is none after all. */
    private function split(InvoiceLine $row, ?string $amount, ?string $quantity = null, ?int $work = null): void
    {
        InvoiceLineLabour::create(['invoice_line_id' => $row->id, 'estimate_line_id' => $work, 'quantity' => $quantity, 'amount' => $amount, 'user_id' => $this->people['finance']->id]);
    }

    /** "Eyni işdir?" */
    private function answer(Deal $deal, InvoiceLine $row, string $answer): void
    {
        MontageAnswer::create(['deal_id' => $deal->id, 'invoice_line_id' => $row->id, 'answer' => $answer, 'user_id' => $this->people['manager']->id]);
    }

    /** The cost of the project as it will be: material, expenses, wages and installation. */
    private function cost(): string
    {
        $sums = new Sums([$this->project->id]);
        [$money, $wages] = [new ProjectMoney($this->project, $sums), $sums->wages()->of($this->project->id)];

        return (string) $money->used()->plus($money->expenses)->plus($wages->accrued)->plus($wages->montage);
    }

    /** @return array<string, string|bool> the cost and all sums of the project, only those that are asked for */
    private function sums(string ...$which): array
    {
        $wages = $this->wages()->of($this->project->id);
        $all = ['cost' => $this->cost(), ...array_map(fn (mixed $sum) => is_bool($sum) ? $sum : (string) $sum, (array) $wages)];

        return array_values($which === [] ? $all : array_map(fn (string $name) => $all[$name], $which));
    }

    private function isPart(): bool
    {
        return $this->wages()->of($this->project->id)->isPart;
    }

    /** @return list<string> of the job of these terms: may still be given to somebody, has been paid to nobody, was given too much */
    private function job(Deal $deal): array
    {
        $job = $this->wages()->jobs[$deal->refresh()->job_id];

        return array_map(fn ($volume) => (string) $volume->strippedOfTrailingZeros(), [$job->free, $job->left, $job->over]);
    }

    /** 500 m² at 8: 180 of them in an approved report are 1 440. Paid 400 and 600: 440 are owed, and a payment does not change the cost. */
    public function test_the_four_thousand_of_the_example(): void
    {
        $deal = $this->deal('Elşən', 'volume', '8', $this->line('1', '500', more: ['name' => 'Suvaq']), ['quantity' => '500']);
        $this->accepted($deal->line, '180', [$deal->id => '180']);
        $this->assertSame(['1440.00', '1440.00', '0.00', '0.00', '1440.00', '0.00', '0.00', false], $this->sums());
        $first = $this->pay($deal, '400');
        $this->pay($deal, '600');
        $this->assertSame(['1440.00', '1440.00', '0.00', '1000.00', '440.00', '0.00', '0.00', false], $this->sums());
        // The new price is for what is still ahead.
        $this->price($deal, '9', '2026-12-28', ['reason' => ''])->assertSessionHasErrors('reason');
        $this->travelTo('2026-12-29 10:00');
        $this->price($deal, '9')->assertSessionHasNoErrors();
        $this->assertSame([['1440.00', '1000.00', '440.00', '0.00'], '4320.00'], [$this->owed($deal), (string) Deals::agreed($this->wages()->deals[$deal->id])]);
        // The 400 come back to the account, and he is owed 840 again.
        $this->reverse($first)->assertSessionHasNoErrors();
        $this->assertSame([['1440.00', '600.00', '840.00', '0.00'], '1440.00'], [$this->owed($deal), $this->cost()]);
    }

    /** 300 accrued and 500 paid are an advance of 200. It covers neither the 70 of somebody else nor his own 900 in another project. */
    public function test_an_advance_covers_nothing_else(): void
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach([$this->people['foreman']->id, $this->people['finance']->id, $this->people['manager']->id]);
        $here = $this->deal('Rauf', 'fixed', '300');
        $there = $this->deal($here->performer, 'fixed', '900', project: $bridge);
        $other = $this->deal('Vaqif', 'fixed', '70');
        foreach ([$here, $there, $other] as $deal) {
            $this->accrue($deal, who: 'director');
        }
        $this->pay($here, '500');
        $wages = new Wages([$this->project->id, $bridge->id]);
        $sums = fn (Project $project) => array_map(strval(...), [$wages->of($project->id)->paid, $wages->of($project->id)->debt, $wages->of($project->id)->advance]);
        $this->assertSame([['500.00', '70.00', '200.00'], ['0.00', '900.00', '0.00']], [$sums($this->project), $sums($bridge)]);
        $this->assertSame([['300.00', '500.00', '0.00', '200.00'], ['900.00', '0.00', '900.00', '0.00'], ['70.00', '0.00', '70.00', '0.00']], [$this->owed($here), $this->owed($there), $this->owed($other)]);
        // Somebody who has nothing to do with this project owes and is owed nothing.
        $this->assertSame(['0.00', '0.00', '0.00', '0.00'], $this->owed($other->performer, $bridge));
    }

    /** A payment says itself what it is. More than the debt is an advance, and somebody has to have seen how much of it is one. */
    public function test_what_a_payment_to_a_master_is(): void
    {
        $deal = $this->deal('Rauf', 'fixed', '900');
        $this->accrue($deal, who: 'director');
        $first = $this->pay($deal, '400');
        $this->assertSame(['part', 'Qismən', $deal->performer_id], [$first->purpose, $first->purposeName(), $first->performer_id]);
        $this->assertRefused('advance', 'Ona borc '.azn('500').' AZN-dir: '.azn('50').' AZN avans olacaq. Avans verirsinizsə, bunu təsdiqləyin.', fn () => $this->payPerformer($deal, $this->bank, '550'));
        // All of it, but he is still at work.
        $this->assertSame('part', $this->payPerformer($deal, $this->bank, '500')->purpose);
        $this->assertRefused('advance', 'Ona borc yoxdur: '.azn('30').' AZN avans olacaq. Avans verirsinizsə, bunu təsdiqləyin.', fn () => $this->payPerformer($deal, $this->bank, '30'));
        $advance = $this->pay($deal, '30');
        $this->assertSame(['advance', 'Avans', ['900.00', '930.00', '0.00', '30.00']], [$advance->purpose, $advance->purposeName(), $this->owed($deal)]);
        // The money comes back as what it was, and to the debt of the same man.
        $this->reverse($advance)->assertSessionHasNoErrors();
        $this->reverse($first)->assertSessionHasNoErrors();
        $this->assertSame([['performer_payment', $deal->performer_id, 'part', '400.00'], ['900.00', '500.00', '400.00', '0.00']], [array_values($first->reversal()->sole()->only(['kind', 'performer_id', 'purpose', 'amount'])), $this->owed($deal)]);
        // Today is his last day, and nothing is owed to him any more.
        $this->leave($deal)->assertSessionHasNoErrors();
        $this->assertSame('part', $this->payPerformer($deal, $this->bank, '399.99')->purpose);
        $last = $this->payPerformer($deal, $this->bank, '0.01');
        $this->assertSame(['last', 'Son ödəniş', "{$last->title()} yazıldı: Rauf"], [$last->purpose, $last->purposeName(), LogEntry::latest('id')->value('text')]);
    }

    public function test_when_a_master_cannot_be_paid(): void
    {
        $deal = $this->deal('Rauf', 'fixed', '440');
        $this->accrue($deal, who: 'director');
        // Somebody of the list, but not of this project.
        $this->assertRefused('project', 'Bu layihədə onunla razılaşma yoxdur: Vaqif. Əvvəlcə razılaşma yazılmalıdır.', fn () => $this->payPerformer($this->performer('Vaqif'), $this->bank, '10', isConfirmed: true));
        $cash = $this->account('Kassa', '100', 'cash');
        $this->assertRefused('amount', '«Kassa» hesabında cəmi '.azn('100').' AZN var. Bundan çox çıxmaq olmaz.', fn () => $this->payPerformer($deal, $cash, '100.01'));
        // Pressed twice, it is one payment.
        $key = ['form_key' => $this->key()];
        $this->assertTrue($this->payPerformer($deal, $cash, '100', $key)->is($this->payPerformer($deal, $cash, '100', $key)));
        $this->assertSame([1, '0.00', '340.00'], [MoneyOperation::count(), $this->balance($cash), $this->owed($deal)[2]]);
        // In a closed project a debt is still paid, and nothing but the debt.
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertRefused('amount', 'Layihə bağlanıb: yalnız borcu ödəmək olar, '.azn('340').' AZN.', fn () => $this->payPerformer($deal, $this->bank, '340.01', isConfirmed: true));
        $this->assertSame('last', $this->payPerformer($deal, $this->bank, '340')->purpose);
        $this->assertRefused('amount', 'Layihə bağlanıb və ona borc yoxdur.', fn () => $this->payPerformer($deal, $this->bank, '1', isConfirmed: true));
        $this->assertSame([2, ['440.00', '440.00', '0.00', '0.00']], [MoneyOperation::count(), $this->owed($deal)]);
    }

    /** 100 m² bought at 12, 60 used: 720, and nobody was paid for the work. The work at 5 is 300: 1 020. 200 of it are paid. */
    public function test_material_and_work_are_the_cost(): void
    {
        $line = $this->line('1', '100');
        $this->receive($this->ordered($line, '100', '12'), '100');
        $this->move($line, 'ver', '60')->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '5', $line);
        $this->approve($this->reported([[$line, '60']], [[$line, '60']]))->assertSessionHasNoErrors();
        $this->assertSame(['720.00', true], $this->sums('cost', 'isPart'));
        $this->accrue($deal, '60');
        $this->pay($deal, '200');
        $this->assertSame(['1020.00', '300.00', '0.00', '200.00', '100.00', '0.00', '0.00', false], $this->sums());
        $this->assertSame('480.00', (string) (new ProjectMoney($this->project))->stockValue());
    }

    /** The customer has brought ten, and only the work costs something: 10 × 4. */
    public function test_material_of_the_customer_costs_nothing(): void
    {
        $line = $this->line('1', '10');
        $this->bring($line, '10', source: 'customer');
        $this->move($line, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'volume', '4', $line);
        $this->approve($this->reported([[$line, '10']], [[$line, '10', 'customer']]))->assertSessionHasNoErrors();
        $this->accrue($deal, '10');
        $money = new ProjectMoney($this->project);
        $this->assertSame(['0.00', 0, '40.00', '40.00', false], [(string) $money->used(), $money->usedUnknown(), ...$this->sums('cost', 'accrued', 'isPart')]);
    }

    /** 900 for a hundred with their installation, 300 of it: a master who is paid for the same work makes it 1 200, until somebody has said that it is the same. */
    public function test_the_same_work_in_an_invoice_and_in_the_wages(): void
    {
        $line = $this->line('14', '100');
        $this->receive($this->ordered($line, '100', '9'), '100');
        $invoice = $this->invoice([[$line, '100', '9']]);
        $row = $invoice->lines()->sole();
        $this->split($row, '300', '100');
        // The price of the goods without the installation is counted apart, so here they stand with all of it.
        $goods = fn () => (string) (new ProjectMoney($this->project))->used();
        $this->assertSame([['300.00', false], '0.00'], [$this->sums('montage', 'isPart'), $goods()]);
        $deal = $this->deal('Elşən', 'volume', '3', $line);
        $this->accepted($line, '100', [$deal->id => '100']);
        $this->assertSame(['300.00', '300.00', '300.00', '300.00', false], $this->sums('accrued', 'montage', 'debt', 'twice', 'isPart'));
        // Nothing more can be given out until somebody has answered, and nobody has taken too much either.
        $this->assertSame(['-100', '0', '0'], $this->job($deal));
        $this->answer($deal, $row, 'same');
        $this->assertSame(['0.00', '300.00', '0.00', '0.00', false], $this->sums('accrued', 'montage', 'debt', 'twice', 'isPart'));
        $this->assertSame([['300.00', '0.00', '0.00', '0.00'], ['0', '0', '0']], [$this->owed($deal), $this->job($deal)]);
        // Other metres of the same work: there are not so many.
        $this->answer($deal, $row, 'shared');
        $this->assertSame([['-100', '0', '100'], ['300.00', '300.00', '0.00']], [$this->job($deal), $this->sums('accrued', 'montage', 'twice')]);
        // Another work after all.
        $this->answer($deal, $row, 'other');
        $this->assertSame([['0', '0', '0'], ['300.00', '300.00', '300.00', '0.00']], [$this->job($deal), $this->sums('accrued', 'montage', 'debt', 'twice')]);
        // The invoice is cancelled, and its answers go with it.
        $this->answer($deal, $row, 'same');
        $this->switchTo('finance')->post(route('invoices.cancel', $invoice->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame([['0', '0', '0'], ['300.00', '0.00', '300.00', '0.00']], [$this->job($deal), $this->sums('accrued', 'montage', 'debt', 'twice')]);
    }

    /** Nobody knows yet how much of the price the installation is. What the master has earned stands apart until the package is divided or somebody says that it is not the same. */
    public function test_a_package_that_nobody_has_divided(): void
    {
        $line = $this->line('14', '100');
        $row = $this->invoice([[$line, '100', '9']])->lines()->sole();
        $this->split($row, null);
        $this->assertSame(['0.00', '0.00', false], $this->sums('accrued', 'montage', 'isPart'));
        $deal = $this->deal('Elşən', 'volume', '3', $line);
        $this->accepted($line, '100', [$deal->id => '100']);
        $held = fn () => (string) $this->wages()->deals[$deal->id]->held;
        // Nor how many metres the supplier has installed, so none are taken off.
        $this->assertSame(['0', '0', '0'], $this->job($deal));
        $this->assertSame([['0.00', '0.00', '0.00', '0.00', true], '300.00'], [$this->sums('accrued', 'montage', 'debt', 'twice', 'isPart'), $held()]);
        // The same work, but of how much? Money that he gets now is an advance.
        $this->answer($deal, $row, 'same');
        $this->pay($deal, '50');
        $this->assertSame([['0.00', '0.00', '50.00', true], '300.00'], [$this->sums('accrued', 'debt', 'advance', 'isPart'), $held()]);
        foreach (['other', 'shared'] as $answer) {
            $this->answer($deal, $row, $answer);
            $this->assertSame([['300.00', '250.00', '0.00', false], '0.00'], [$this->sums('accrued', 'debt', 'advance', 'isPart'), $held()]);
        }
        // There was no installation in this price after all.
        $this->answer($deal, $row, 'same');
        $this->split($row, '0');
        $this->assertSame([['300.00', '0.00', '250.00', false], []], [$this->sums('accrued', 'montage', 'debt', 'isPart'), $this->wages()->montage]);
    }

    /** The installation in the invoice costs 300, and of the same work he has earned 120 by now. No more than that may stand there twice, and no more than that is taken off. */
    public function test_an_invoice_takes_off_no_more_than_he_has_earned(): void
    {
        $line = $this->line('14', '100');
        $row = $this->invoice([[$line, '100', '9']])->lines()->sole();
        $this->split($row, '300', '40');
        $deal = $this->deal('Elşən', 'volume', '3', $line, ['starts_on' => '2026-12-20']);
        $this->accepted($line, '40', [$deal->id => '40'], daysAgo: 1);
        $this->assertSame(['120.00', '300.00', '120.00', '120.00'], $this->sums('accrued', 'montage', 'debt', 'twice'));
        $this->answer($deal, $row, 'same');
        $this->assertSame([['0.00', '300.00', '0.00', '0.00'], '120.00'], [$this->sums('accrued', 'montage', 'debt', 'twice'), (string) $this->wages()->deals[$deal->id]->deducted]);
        // What he earns later is taken off, too, until the three hundred are used up.
        $this->accepted($line, '80', [$deal->id => '80']);
        $this->assertSame(['60.00', '300.00', '60.00', '0.00'], $this->sums('accrued', 'montage', 'debt', 'twice'));
        // Whoever is going to work there is asked about beforehand. If the project is closed before his first day, there is nothing to ask.
        $later = $this->deal('Rauf', 'volume', '3', $line, ['starts_on' => '2027-01-05', 'job' => Deals::OTHER]);
        $this->assertSame(["{$later->id}.{$row->id}"], array_keys($this->wages()->asked));
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([], $this->wages()->asked);
    }

    /** Two invoices with installation and two masters on one line. If all of that is the same work, the cost comes down by what stands there twice: by no more than they have earned, and by no more than the invoices have. */
    public function test_what_may_be_counted_twice(): void
    {
        $line = $this->line('14', '500');
        [$first, $second] = [$this->invoice([[$line, '100', '9']])->lines()->sole(), $this->invoice([[$line, '50', '9']])->lines()->sole()];
        $this->split($first, '300');
        $this->split($second, '100');
        $deal = $this->deal('Elşən', 'volume', '3', $line, ['starts_on' => '2026-12-20']);
        $this->accepted($line, '40', [$deal->id => '40'], daysAgo: 1);
        $this->assertSame(['120.00', '400.00', '120.00'], $this->sums('accrued', 'montage', 'twice'));
        $other = $this->deal('Rauf', 'volume', '5', $line, ['job' => Deals::OTHER]);
        $this->accepted($line, '100', [$deal->id => '0', $other->id => '100']);
        $this->assertSame(['620.00', '400.00', '400.00'], $this->sums('accrued', 'montage', 'twice'));
        // All three hundred of the first invoice are his work, so nobody else can have done it: the hundred of the second one is left to ask about.
        $this->answer($other, $first, 'same');
        $this->assertSame(['320.00', '400.00', '100.00'], $this->sums('accrued', 'montage', 'twice'));
        // Until this package is divided, nothing of what they have earned is counted, and so nothing is counted twice.
        $this->split($this->invoice([[$line, '10', '9']])->lines()->sole(), null);
        $this->assertSame(['0.00', '400.00', '0.00'], $this->sums('accrued', 'montage', 'twice'));
    }

    /** Of the same work only what is above the sum of the invoice belongs to the master: 500 − 300. */
    public function test_of_the_same_work_only_what_is_above_the_invoice(): void
    {
        [$goods, $work] = [$this->line('14', '100'), $this->line('15', '100', more: ['name' => 'Quraşdırma', 'kind' => 'work', 'purchase_price' => null])];
        $row = $this->invoice([[$goods, '100', '9']])->lines()->sole();
        $this->split($row, '300', '100', $work->id);
        $deal = $this->deal('Elşən', 'volume', '5', $work);
        $this->accepted($work, '100', [$deal->id => '100']);
        $this->answer($deal, $row, 'same');
        $this->assertSame(['500.00', '200.00', '300.00', '200.00'], $this->sums('cost', 'accrued', 'montage', 'debt'));
        // The total above the list is that of the column under it, and what the invoice has already is said beside both.
        $this->switchTo('finance')->get(route('deals', $this->project->id))->assertSeeInOrder(['<dt>Hesablanıb</dt><dd>500,00 AZN', 'invoysdadır: 300,00', '<dt>Borc</dt><dd>200,00 AZN', '<span>500,00', 'invoysdadır: 300,00'], false);
        // Another master of the same line: nothing of the three hundred is left for him.
        $second = $this->deal('Rauf', 'volume', '1', $work, ['job' => Deals::OTHER]);
        $this->answer($second, $row, 'same');
        $this->accrue($second, '100');
        $this->assertSame(['600.00', '300.00', '300.00'], $this->sums('cost', 'accrued', 'debt'));
        // A line of nothing but installation is no goods.
        $this->invoice([[$goods, '10', '7']])->lines()->sole()->forceFill(['is_labour' => true])->save();
        $this->assertSame(['370.00', [['100', '300.00'], ['10', '70.00']]], [$this->sums('montage')[0], array_map(fn (object $row) => [(string) $row->volume->strippedOfTrailingZeros(), (string) $row->amount], array_values($this->wages()->montage))]);
    }

    /** Two invoices and two masters: Elşən has worked in both, Rauf only in the first one. Whoever is counted first, each of the two sums of 500 is in the cost once. */
    public function test_two_masters_and_two_invoices_crosswise(): void
    {
        $line = $this->line('14', '500');
        [$first, $second] = array_map(fn (string $number) => $this->invoice([[$line, '100', '9']], ['number' => $number])->lines()->sole(), ['A-1', 'A-2']);
        $this->split($first, '500', '100');
        $this->split($second, '500', '100');
        [$elshan, $rauf] = [$this->deal('Elşən', 'volume', '5', $line, ['starts_on' => '2026-12-14']), $this->deal('Rauf', 'volume', '5', $line, ['starts_on' => '2026-12-14', 'job' => Deals::OTHER])];
        $this->accepted($line, '100', [$elshan->id => '100', $rauf->id => '0'], daysAgo: 2);
        $this->accepted($line, '100', [$elshan->id => '0', $rauf->id => '100'], daysAgo: 1);
        $sums = fn () => $this->sums('cost', 'accrued', 'montage', 'debt', 'twice');
        $this->assertSame(['2000.00', '1000.00', '1000.00', '1000.00', '1000.00'], $sums());
        $this->answer($elshan, $first, 'same');
        $this->answer($elshan, $second, 'same');
        $this->answer($rauf, $second, 'other');
        // Elşən fills the first invoice. If Rauf is in it as well, Elşən must be in the second one.
        $this->assertSame(['1500.00', '500.00', '1000.00', '500.00', '500.00'], $sums());
        $this->answer($rauf, $first, 'same');
        $this->assertSame(['1000.00', '0.00', '1000.00', '0.00', '0.00'], $sums());
        $this->assertSame([['500.00', '0.00', '0.00', '0.00'], ['500.00', '0.00', '0.00', '0.00']], [$this->owed($elshan), $this->owed($rauf)]);
        // Only 200 of the second invoice were installation: so much of the two is above both invoices.
        $this->split($second, '200', '100');
        $this->assertSame(['1000.00', '300.00', '700.00', '300.00', '0.00'], $sums());
    }

    /** Whoever writes the report says who did the work. The rest was done by our own people or by the supplier, and nobody waits for a pay for it. */
    public function test_what_others_have_done(): void
    {
        $line = $this->line('1', '500');
        $this->accepted($line, '50', daysAgo: 20);
        $deal = $this->deal('Elşən', 'volume', '8', $line, ['starts_on' => '2026-12-10']);
        // Before his first day.
        $this->assertSame(['0', '0', '0'], $this->job($deal));
        $this->accepted($line, '400', [$deal->id => '400'], daysAgo: 2);
        $this->accepted($line, '100', [$deal->id => '0'], daysAgo: 1);
        // Nobody waits for the hundred that others have done, but the manager may still give them to him.
        $this->assertSame(['100', '0', '0'], $this->job($deal));
        // The supplier has installed this hundred, and it is not taken off twice.
        $this->split($this->invoice([[$line, '100', '9']])->lines()->sole(), '300', '100');
        $this->assertSame([['0', '0', '0'], false], [$this->job($deal), $this->isPart()]);
        // Nobody has said who did this: it waits.
        $this->accepted($line, '20');
        $this->assertSame([['20', '20', '0'], true], [$this->job($deal), $this->isPart()]);
        // He has left before that day.
        $this->leave($deal, '2026-12-27')->assertSessionHasNoErrors();
        $this->assertSame([['0', '0', '0'], false], [$this->job($deal), $this->isPart()]);
    }

    /** The foreman has said of a day that he did none of it, and then somebody writes that he had left before. That day is not his any more, and what others did on it takes nothing off the days that are. */
    public function test_what_others_did_after_his_last_day(): void
    {
        $line = $this->line('1', '500');
        $deal = $this->deal('Elşən', 'volume', '8', $line, ['starts_on' => '2026-12-10']);
        $this->accepted($line, '60', daysAgo: 16);
        $this->accepted($line, '100', [$deal->id => '0'], daysAgo: 10);
        $this->assertSame(['160', '60', '0'], $this->job($deal));
        $this->leave($deal, '2026-12-16')->assertSessionHasNoErrors();
        $this->assertSame([['60', '60', '0'], true], [$this->job($deal), $this->isPart()]);
    }

    /** 800 were paid as an expense for 100 m² before there were terms: 80 × 8 + 800 are 1 440, and he is owed 640. */
    public function test_an_expense_of_former_times_stays_what_it_is(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null]);
        $this->spend('800');
        $deal = $this->deal('Elşən', 'volume', '8', $line, ['quantity' => '500', 'settled_quantity' => '100']);
        $this->accepted($line, '180');
        $this->assertSame([['80', '80', '0'], true], [$this->job($deal), $this->isPart()]);
        $this->accrue($deal, '80');
        $this->assertSame(['1440.00', '640.00', false], $this->sums('cost', 'debt', 'isPart'));
        $this->assertSame([1, '3200.00'], [Expense::count(), (string) Deals::agreed($this->wages()->deals[$deal->id])]);
    }

    /** Every reason why the cost is not all of it, and that it goes away. */
    public function test_what_is_not_known_yet(): void
    {
        $line = $this->line('1', '500');
        $this->assertFalse($this->isPart());
        // Terms without a price, from their first day on.
        $deal = $this->deal('Elşən', 'volume', line: $line, more: ['starts_on' => '2026-12-29'], who: 'manager');
        $this->assertFalse($this->isPart());
        $this->travelTo('2026-12-29 10:00');
        $this->assertTrue($this->isPart());
        $this->price($deal, '8')->assertSessionHasNoErrors();
        $this->assertFalse($this->isPart());
        // Work that was accepted and paid to nobody.
        $this->accepted($line, '10');
        $this->assertTrue($this->isPart());
        $this->accrue($deal, '10');
        $this->assertFalse($this->isPart());
        // Something waits for the director.
        $waits = $this->accrue($this->deal('Rauf', 'fixed', '100'));
        $this->assertSame([true, '0.00', '100.00'], [$this->isPart(), $this->owed($waits->deal)[0], (string) $this->wages()->deals[$waits->deal_id]->waiting]);
        app(Accruing::class)->decide($waits, $this->people['director'], false, 'İş bitməyib');
        $this->assertFalse($this->isPart());
        // Somebody was written at the gate.
        $gate = $this->arrived('Tural');
        $this->assertTrue($this->isPart());
        $this->switchTo('director');
        app(Deals::class)->update($gate, $this->people['director'], ['kind' => 'day', 'starts_on' => '2026-12-29', 'responsible_id' => null, 'price' => '35'], fn () => null);
        $this->assertFalse($this->isPart());
        // The days of a month that is over.
        $this->travelTo('2027-01-01 10:00');
        $this->assertTrue($this->isPart());
        $this->confirmSalaries('2026-12-01');
        $this->assertFalse($this->isPart());
        // An accrual without a sum.
        $whole = $this->deal('Vaqif', 'fixed', line: null, who: 'manager');
        $this->accrue($whole, who: 'director');
        $this->price($whole, '0')->assertSessionHasNoErrors();
        $this->assertSame([false, '0.00', 'confirmed'], [$this->isPart(), $this->owed($whole)[2], Accrual::latest('id')->value('status')]);
        // Who is not counted anywhere: terms that were over before they began.
        $this->deal('Kamran', 'day', more: ['starts_on' => '2027-01-05'], who: 'manager');
        $this->closeProject()->assertSessionHasNoErrors();
        $this->travelTo('2027-03-01 10:00');
        $this->assertFalse($this->isPart());
    }

    /** On its last day a month can be confirmed already. That says nothing about the one before, which nobody has confirmed. */
    public function test_a_confirmed_month_does_not_hide_the_one_before(): void
    {
        $this->travelTo('2026-12-31 18:00');
        $deal = $this->deal('Vaqif', 'month', '1500', more: ['starts_on' => '2026-11-01']);
        $open = fn () => [$this->wages()->deals[$deal->id]->months, $this->isPart()];
        $this->assertSame([1, true], $open());
        $this->confirmSalaries('2026-12-01', unmarkedWorked: true);
        $this->assertSame([1, true], $open());
        $this->confirmSalaries('2026-11-01', unmarkedWorked: true);
        $this->assertSame([0, false], $open());
        $this->travelTo('2027-02-01 10:00');
        $this->assertSame([1, true], $open());
        // He leaves on the 10th, so from the 11th on this month is open as well, and it is confirmed before the one that is.
        $this->travelTo('2027-02-11 10:00');
        $this->leave($deal, '2027-02-10')->assertSessionHasNoErrors();
        $this->confirmSalaries('2027-02-01', unmarkedWorked: true);
        $this->assertSame([1, true], $open());
        $this->confirmSalaries('2027-01-01', unmarkedWorked: true);
        $this->assertSame([0, false], $open());
    }

    /** The panel shows many projects, and the money of all of them is asked for once. */
    public function test_all_projects_of_a_page_are_read_at_once(): void
    {
        $line = $this->line('1', '500');
        $deal = $this->deal('Elşən', 'volume', '8', $line);
        $this->accepted($line, '10', [$deal->id => '10']);
        $this->arrived('Rauf');
        $this->deal('Vaqif', 'day', '35', more: ['starts_on' => '2026-12-01']);
        $this->split($this->invoice([[$line, '100', '9']])->lines()->sole(), '300', '100');
        $this->pay($deal, '10');
        $this->spend('50');
        $count = function (array $projects): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $sums = new Sums($projects);
            foreach ($projects as $id) {
                [$sums->of($id), $sums->wages()->of($id)];
            }

            return count(DB::getQueryLog());
        };
        $one = $count([$this->project->id]);
        $this->assertLessThan(16, $one);
        $more = array_map(fn (int $number) => $this->makeProject("Obyekt {$number}")->id, range(1, 9));
        foreach ($more as $id) {
            $this->arrived("Usta {$id}", project: Project::find($id));
        }
        $this->assertSame($one, $count([$this->project->id, ...$more]));
        // What nobody asks for is not read.
        DB::flushQueryLog();
        (new Sums([$this->project->id]))->of($this->project->id);
        $this->assertSame([], array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query) => str_contains($query, 'deals')));
        $this->assertSame('10.00', (string) Debts::performersPaid([$this->project->id])["{$deal->performer_id}.{$this->project->id}"]);
    }
}
