<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Contract;
use App\Models\MoneyOperation;
use App\Support\Money\Cash;
use App\Support\Money\Money;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Settled;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** The contract and the money of the customer on any day, with the numbers of the check of step 22. */
class SettledTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private Account $bank;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-01 10:00');
        $this->buildProject();
        $this->bank = $this->account();
    }

    private function signed(string $amount): Contract
    {
        $contract = (new Contract)->forceFill(['project_id' => $this->project->id, 'number' => 'M-1', 'dated_on' => today(), 'vat' => 'ƏDV-siz', 'starts_on' => today(), 'ends_on' => '2027-06-30', 'customer_name' => 'Sifarişçi MMC', 'representative' => 'Əli', 'manager_id' => $this->people['manager']->id, 'amount' => $amount, 'estimate_amount' => $amount, 'budget' => '0', 'unpriced' => 0, 'user_id' => $this->people['director']->id, 'form_key' => $this->key()]);
        $contract->save();

        return $contract;
    }

    private function change(string $amount): void
    {
        DB::table('changes')->insert(['project_id' => $this->project->id, 'number' => DB::table('changes')->count() + 1, 'status' => 'approved', 'what' => 'Əlavə iş', 'asked_by' => 'phone', 'amount' => $amount, 'days' => 0, 'decided_at' => now(), 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
    }

    private function refund(string $amount, ?string $day = null): MoneyOperation
    {
        $this->switchTo('finance');

        return app(Money::class)->giveBack($this->project, auth()->user(), ['from_account_id' => $this->bank->id, 'amount' => $amount, 'happened_on' => $day ?? today()->format('Y-m-d'), 'reason' => 'Müqavilə azalıb', 'form_key' => $this->key()]);
    }

    /** @return list<?string> first, changes, now, came, rest, extra */
    private function settled(?string $day = null): array
    {
        return array_map(fn (?BigDecimal $sum) => $sum === null ? null : (string) $sum, array_values((array) (new Settled([$this->project->id], $day))->of($this->project->id)));
    }

    public function test_what_is_still_to_come(): void
    {
        $this->income($this->bank, '20000');
        $this->assertSame([null, null, null, '20000.00', null, null], $this->settled());
        $contract = $this->signed('200000');
        $this->travelTo('2026-12-10 10:00');
        $second = $this->income($this->bank, '15000');
        $this->assertSame(['200000.00', '0.00', '200000.00', '35000.00', '165000.00', '0.00'], $this->settled());
        $this->travelTo('2026-12-15 10:00');
        $this->change('1000');
        $this->assertSame(['200000.00', '1000.00', '201000.00', '35000.00', '166000.00', '0.00'], $this->settled());
        $this->assertSame('201000.00', (string) $contract->fresh()->sum()->toScale(2));
        // Every paper of the project leads to itself.
        $this->switchTo('finance')->get(route('summary.customers', ['layihe' => $this->project->id]))->assertOk()->assertSee(route('contracts.show', $this->project->id))->assertSee(route('changes.show', DB::table('changes')->value('id')))->assertSee(route('cash', ['hesab' => $this->bank->id]));
        // Every day keeps what it has said.
        $this->assertSame([null, null, null, '0.00', null, null], $this->settled('2026-11-30'));
        $this->assertSame(['200000.00', '0.00', '200000.00', '20000.00', '180000.00', '0.00'], $this->settled('2026-12-09'));
        $this->reverse($second)->assertSessionHasNoErrors();
        $this->assertSame('35000.00', $this->settled('2026-12-14')[3]);
        $this->assertSame(['20000.00', '181000.00'], [$this->settled()[3], $this->settled()[4]]);
    }

    public function test_money_goes_back_to_the_customer(): void
    {
        $this->signed('200000');
        $this->travelTo('2026-12-05 10:00');
        $income = $this->income($this->bank, '190000');
        $this->change('-20000');
        $this->assertSame(['180000.00', '190000.00', '0.00', '10000.00'], array_slice($this->settled(), 2));
        $before = $this->balance($this->bank);
        $this->assertRefused('amount', "Sifarişçidən bu günə qədər cəmi 190\u{A0}000,00 AZN gəlib. Bundan çox qaytarmaq olmaz.", fn () => $this->refund('190000.01'));
        $this->assertRefused('amount', 'Bu günə qədər sifarişçidən bu layihə üçün pul gəlməyib.', fn () => $this->refund('1', '2026-12-04'));
        $back = $this->refund('10000');
        $this->assertSame(['180000.00', '180000.00', '0.00', '0.00'], array_slice($this->settled(), 2));
        $this->assertSame('10000.00', (string) BigDecimal::of($before)->minus($this->balance($this->bank)));
        // It is no cost, and neither is it a payment for the project.
        $money = new ProjectMoney($this->project);
        $this->assertSame(['0.00', '0.00', '180000.00'], [(string) $money->paid, (string) $money->cost(), (string) $money->flow()]);
        $this->reverse($income)->assertSessionHasErrorsIn("geri{$income->id}", ['reason']);
        $this->reverse($back)->assertSessionHasNoErrors();
        $this->reverse($income)->assertSessionHasNoErrors();
        $this->assertSame('0.00', $this->settled()[3]);
        // In a closed project, too.
        $this->income($this->bank, '500');
        $this->project->update(['status' => 'closed']);
        $this->refund('100');
        $this->assertSame('400.00', $this->settled()[3]);
    }

    public function test_the_refund_has_a_form_of_its_own(): void
    {
        $form = route('cash.create', 'sifarisciye');
        $this->switchTo('finance')->get(route('cash'))->assertSeeInOrder(['Daxilolma yaz', $form, 'Sifarişçiyə qaytarılıb', 'Təchizatçı pul qaytarıb'], false);
        $this->get($form)->assertRedirect(route('cash'))->assertSessionHas('warning', 'Sifarişçilərdən hələ pul gəlməyib, ona görə qaytarılası məbləğ yoxdur.');
        $this->income($this->bank, '500');
        // Whoever has another project has nothing to do with this one.
        $this->makeProject('Bağça');
        $this->switchTo('finance')->get($form)->assertOk()->assertSee('gəlib: 500,00 AZN')->assertDontSee('Bağça');
        $typed = ['project_id' => $this->project->id, 'from_account_id' => $this->bank->id, 'amount' => '120,50', 'happened_on' => '2026-12-01', 'reason' => 'Müqavilə azalıb', 'document' => 'Q-3', 'form_key' => $this->key()];
        $this->post($form, [...$typed, 'reason' => ''])->assertSessionHasErrors(['reason' => 'Səbəbi yazın.']);
        $this->post($form, [...$typed, 'amount' => '500,01'])->assertSessionHasErrors('amount');
        $this->post($form, $typed)->assertRedirect(route('cash'))->assertSessionHas('success', 'Yazıldı.');
        $this->post($form, $typed)->assertSessionHas('warning', 'Bu əməliyyat artıq yazılıb, təkrar yazılmadı. Səhvdirsə, onu geri alın.');
        $this->assertSame(['379.50', 'Q-3'], [$this->settled()[3], MoneyOperation::where('kind', 'customer_refund')->sole()->document]);
        $this->assertStringContainsString('Sifarişçiyə qaytarılıb', $said = $this->said($this->get(route('cash'))));
        $this->assertStringContainsString('Səbəb: Müqavilə azalıb', $said);
        // It makes the income of the period smaller, and turned back it leaves the same column.
        $income = fn (): string => (string) Cash::report('2026-12-01', '2026-12-31')->sole()['income'];
        $this->assertSame('379.50', $income());
        $this->reverse(MoneyOperation::where('kind', 'customer_refund')->sole())->assertSessionHasNoErrors();
        $this->assertSame('500.00', $income());
        // A project of others and a role that writes no money.
        $this->post($form, [...$typed, 'project_id' => $this->makeProject('Yad')->id, 'form_key' => $this->key()])->assertSessionHasErrors('project_id');
        foreach (['manager', 'buyer', 'customer'] as $who) {
            $this->switchTo($who)->get($form)->assertForbidden();
            $this->post($form, $typed)->assertForbidden();
        }
    }
}
