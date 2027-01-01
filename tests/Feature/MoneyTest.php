<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\LogEntry;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Support\Control\Panel;
use App\Support\Money\Cash;
use App\Support\Money\Debts;
use App\Support\Money\ProjectMoney;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use LogicException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

/** Payments, expenses, the cash box and the bank. */
class MoneyTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function operate(string $form, array $data): TestResponse
    {
        return $this->switchTo('finance')->post(route('cash.create', $form), ['amount' => '100', 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key(), ...$data]);
    }

    private function income(Account $account, string $amount, array $more = []): TestResponse
    {
        return $this->operate('daxilolma', ['project_id' => $this->project->id, 'to_account_id' => $account->id, 'purpose' => 'part', 'amount' => $amount, ...$more]);
    }

    private function giveBack(Account $account, string $amount, array $more = []): TestResponse
    {
        return $this->operate('qaytarma', ['advance' => "{$this->supplier->id}-{$this->project->id}", 'to_account_id' => $account->id, 'amount' => $amount, ...$more]);
    }

    /** 100 pieces for 1 000 are paid and 20 of them went back: the supplier has 200 that are not his. */
    private function overpaid(Account $account): MoneyOperation
    {
        $line = $this->line('1', '1000');
        $receipt = $this->bring($line, '100', '10');
        $this->invoice([[$line, '100', '10']]);
        $payment = $this->paid($account, '1000');
        $this->move($line, 'techizatciya', '20', ['receipt_line_id' => $receipt->lines()->sole()->id, 'reason' => 'Qüsurlu'])->assertSessionHasNoErrors();

        return $payment;
    }

    private function money(?Project $project = null): ProjectMoney
    {
        return new ProjectMoney($project ?? $this->project);
    }

    // Payments

    public function test_a_payment_without_a_choice_goes_to_the_oldest_invoices_first(): void
    {
        $line = $this->line('1', '1000');
        $new = $this->invoice([[$line, '10', '10']]);
        $old = $this->invoice([[$line, '10', '7']], ['dated_on' => today()->subDays(9)->format('Y-m-d')]);
        $payment = $this->paid($this->account(), '120');
        $this->assertSame([[$old->id, '70.00'], [$new->id, '50.00']], $payment->allocations->map(fn ($part) => [$part->invoice_id, $part->amount])->all());
        $this->assertNumbers(['50'], [$this->debt()->debt()]);
        $this->get(route('invoices.show', $old->id))->assertSee('Ödənilib')->assertDontSee('Ödəniş yaz');
        $this->get(route('invoices.show', $new->id))->assertSee('Qismən ödənilib');
    }

    public function test_one_payment_closes_several_invoices_and_one_invoice_is_paid_in_parts(): void
    {
        $line = $this->line('1', '1000');
        [$a, $b] = [$this->invoice([[$line, '10', '10']]), $this->invoice([[$line, '10', '20']])];
        $bank = $this->account(balance: '1000');
        $this->paid($bank, '250', ["{$a->id}-{$this->project->id}" => '100', "{$b->id}-{$this->project->id}" => '150']);
        $this->assertNumbers(['0', '50'], array_values($this->debt()->left));
        $this->paid($bank, '20,50', ["{$b->id}-{$this->project->id}" => '20,50']);
        $this->paid($bank, '29.5');
        $this->assertNumbers(['0', '0'], [$this->debt()->debt(), $this->debt()->advance]);
        $this->assertSame('700.00', $this->balance($bank));
    }

    public function test_a_payment_must_fit_its_invoices(): void
    {
        $invoice = $this->invoice([[$this->line('1', '1000'), '10', '10']]);
        $bank = $this->account();
        $key = "{$invoice->id}-{$this->project->id}";
        $this->pay($bank, '200', [$key => '101'])->assertSessionHasErrors("rows.{$key}");
        $this->pay($bank, '50', [$key => '60'])->assertSessionHasErrors('amount');
        $this->pay($bank, '50', [($invoice->id + 1000).'-1' => '50'])->assertSessionHasErrors('project');
        $this->pay($bank, '50', [$key => 'abc'])->assertSessionHasErrors("rows.{$key}");
        foreach (['amount' => ['amount' => '0'], 'account_id' => ['account_id' => $bank->id + 1000], 'happened_on' => ['happened_on' => today()->addDay()->format('Y-m-d')], 'supplier_id' => ['supplier_id' => $invoice->supplier_id + 1000]] as $field => $wrong) {
            $this->pay($bank, '50', more: $wrong)->assertSessionHasErrors($field);
        }
        // Part of it is chosen and the rest is left over: that is asked about.
        $this->pay($bank, '100', [$key => '60'])->assertSessionHasErrors('advance_project_id');
        $this->pay($bank, '100', [$key => '60'], ['advance_project_id' => $this->makeProject('Gizli')->id])->assertSessionHasErrors('advance_project_id');
        $this->assertSame(0, MoneyOperation::count());
    }

    public function test_the_second_press_pays_once(): void
    {
        $this->invoice([[$this->line('1', '1000'), '10', '10']]);
        $form = $this->paymentForm($bank = $this->account(balance: '1000'), '40');
        $this->switchTo('finance')->post(route('payments.create'), $form)->assertSessionHas('success');
        $payment = MoneyOperation::sole();
        $this->post(route('payments.create'), $form)->assertRedirect(route('payments.show', $payment->id))->assertSessionHas('warning');
        // "Back", and another sum: a written payment does not change.
        $this->post(route('payments.create'), [...$form, 'amount' => '99'])->assertSessionHas('warning');
        $this->assertSame(['960.00', '40.00'], [$this->balance($bank), MoneyOperation::sole()->amount]);
    }

    public function test_a_wrong_payment_is_turned_back_with_a_reason(): void
    {
        $invoice = $this->invoice([[$this->line('1', '1000'), '10', '10']]);
        $payment = $this->paid($cash = $this->account('Kassa', '500', 'cash'), '100');
        $this->reverse($payment, '')->assertSessionHasErrorsIn("geri{$payment->id}", 'reason');
        $this->reverse($payment, 'Başqa təchizatçı')->assertSessionHas('success')->assertRedirect(route('payments.show', $payment->id));
        $this->assertSame(['500.00', 2], [$this->balance($cash), MoneyOperation::count()]);
        $this->assertNumbers(['100', '0'], [$this->debt()->debt(), $this->debt()->paid]);
        $this->get(route('payments.show', $payment->id))->assertSee('Başqa təchizatçı')->assertSee('Geri alınıb')->assertDontSee('Ödənişi geri al');
        $this->get(route('invoices.show', $invoice->id))->assertSee('Ödəniş yaz');
        $this->reverse($payment)->assertSessionHasErrors('project');
        $this->reverse(MoneyOperation::latest('id')->first())->assertSessionHasErrors('project');
        $this->assertSame(2, MoneyOperation::count());
        $this->assertSame(1, LogEntry::where('text', 'like', '%geri alındı: Başqa təchizatçı')->count());
    }

    public function test_a_written_operation_can_be_neither_changed_nor_deleted(): void
    {
        $this->income($this->account(), '100')->assertSessionHasNoErrors();
        foreach ([fn (MoneyOperation $operation) => $operation->update(['amount' => '1']), fn (MoneyOperation $operation) => $operation->delete()] as $change) {
            try {
                $change(MoneyOperation::sole());
                $this->fail('It was changed.');
            } catch (LogicException) {
                $this->assertSame('100.00', MoneyOperation::sole()->amount);
            }
        }
    }

    // Money that a supplier gives back

    public function test_money_that_a_supplier_gives_back_comes_out_of_the_advance(): void
    {
        $cash = $this->account('Kassa', '1000', 'cash');
        $form = route('cash.create', 'qaytarma');
        $this->overpaid($cash);
        $this->assertNumbers(['200', '0'], [$this->debt()->advance, $this->debt()->debt()]);
        $this->assertStringContainsString('Metal MMC, L-001 Məktəb, avans: 200,00 AZN', $this->said($this->switchTo('finance')->get($form)->assertOk()));
        $this->giveBack($cash, '200.01')->assertSessionHasErrors(['amount' => 'Bu təchizatçıda həmin layihə üzrə cəmi '.azn('200').' AZN avans var. Bundan çox qaytarıla bilməz.']);
        $key = $this->key();
        $this->giveBack($cash, '150', ['form_key' => $key])->assertRedirect(route('cash'))->assertSessionHas('success', 'Yazıldı.');
        $this->giveBack($cash, '50')->assertSessionHasNoErrors();
        // By now nobody has an advance, and the second press is no mistake for all that.
        $this->giveBack($cash, '150', ['form_key' => $key])->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->get($form)->assertRedirect(route('cash'))->assertSessionHas('warning', 'Təchizatçılarda avans yoxdur. Material geri verilibsə, əvvəlcə anbarda onun qaytarılması yazılmalıdır.');
        $this->giveBack($cash, '0.01')->assertSessionHasErrors('amount');

        $this->assertSame('200.00', $this->balance($cash));
        $this->assertNumbers(['800', '0', '0'], [$this->debt()->paid, $this->debt()->advance, $this->debt()->debt()]);
        $this->assertNumbers(['800', '0', '0'], [$this->money()->paid, $this->money()->advance, $this->money()->debt]);
        // In the cash it came in: it takes nothing off what was paid.
        $report = Cash::report(today()->format('Y-m-d'), today()->format('Y-m-d'))->sole();
        $this->assertNumbers(['200', '1000', '200'], [$report['income'], $report['paid'], $report['end']]);
        $this->assertStringContainsString('Təchizatçıdan qaytarılan pul Metal MMC, L-001 Məktəb Yazdı: Finance Kassa +50,00', $this->said($this->get(route('cash'))->assertOk()));
        // The figure of the panel is still the sum of what stands behind it.
        $panel = new Panel($this->project);
        $this->assertNumbers(['800', '800'], [$panel->figure('odenilib'), Debts::sum($panel->behind('odenilib')->pluck('value'))]);
        $this->switchTo('director')->get(route('panel.show', [$this->project->id, 'odenilib']))->assertOk()->assertSee('-150,00')->assertSee(route('cash', ['hesab' => $cash->id]).'#emeliyyatlar');

        // The next invoice is not paid with money that is here again.
        $this->invoice([[$this->line('2', '1000'), '20', '10']]);
        $this->assertNumbers(['200', '0'], [$this->debt()->debt(), $this->debt()->advance]);
        $this->assertStringContainsString(MoneyOperation::where('amount', '150')->sole()->title().' yazıldı: Metal MMC', LogEntry::pluck('text')->implode("\n"));
    }

    public function test_the_card_of_a_supplier_shows_the_money_that_came_back_with_a_minus(): void
    {
        $cash = $this->account('Kassa', '1000', 'cash');
        $this->overpaid($cash);
        $this->giveBack($cash, '150', ['document' => 'Qəbz 7'])->assertSessionHasNoErrors();
        $this->giveBack($cash, '50')->assertSessionHasNoErrors();
        [$back, $wrong] = MoneyOperation::where('kind', 'supplier_refund')->orderBy('id')->get()->all();
        $this->reverse($wrong)->assertSessionHasNoErrors();
        $card = fn (string $who) => $this->said($this->switchTo($who)->get(route('suppliers.show', $this->supplier->id))->assertOk());
        $day = today()->format('d.m.Y');
        foreach (['director', 'finance', 'buyer'] as $who) {
            $this->assertStringContainsString("1 000,00 AZN {$wrong->title()} {$day}, L-001 Məktəb, Kassa Geri alınıb {$back->title()} {$day}, L-001 Məktəb, Kassa, Qəbz 7 −150,00 AZN", $card($who), $who);
        }
        $this->assertStringContainsString("Təchizatçıdan qaytarılan pul № {$back->id}", $card('manager'));
        $this->assertStringNotContainsString('150,00', $card('manager'));
        $this->assertStringNotContainsString('qaytarılan pul', $card('storekeeper'));
        // Of another project nobody hears.
        $this->project->members()->detach($this->people['buyer']);
        $this->assertStringNotContainsString('qaytarılan pul', $card('buyer'));
    }

    public function test_a_payment_is_not_turned_back_while_a_part_of_it_has_come_back(): void
    {
        $cash = $this->account('Kassa', '1000', 'cash');
        $payment = $this->overpaid($cash);
        $this->giveBack($cash, '200')->assertSessionHasNoErrors();
        $this->reverse($payment)->assertSessionHasErrorsIn("geri{$payment->id}", ['reason' => 'Təchizatçı bu pulun bir hissəsini artıq qaytarıb. Əvvəlcə qaytarılan pulu geri alın.']);
        $this->assertSame(['800.00', '200.00'], [(string) $this->debt()->paid, $this->balance($cash)]);
        // The other way round it goes, and everything is as it was before the payment.
        $back = MoneyOperation::where('kind', 'supplier_refund')->sole();
        $this->assertSaidIn('emeliyyatlar', 'Əməliyyat geri alındı.', $this->reverse($back)->assertSessionHasNoErrors());
        $this->assertSame(['1000.00', '200.00', '0.00'], [(string) $this->debt()->paid, (string) $this->debt()->advance, $this->balance($cash)]);
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->assertSame(['0.00', '800.00', '1000.00'], [(string) $this->debt()->paid, (string) $this->debt()->debt(), $this->balance($cash)]);
    }

    public function test_goods_taken_over_again_after_their_money_came_back_are_owed_again(): void
    {
        $bank = $this->account();
        $small = $this->invoice([[$this->line('2', '1000'), '1', '30']], ['dated_on' => today()->subDays(9)->format('Y-m-d')]);
        $this->paid($bank, '30');
        $this->overpaid($bank);
        $this->giveBack($bank, '200')->assertSessionHasNoErrors();
        $this->switchTo('storekeeper')->post(route('stock.reverse', StockMovement::where('kind', 'supplier_return')->sole()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertNumbers(['200', '0'], [$this->debt()->debt(), $this->debt()->advance]);
        // No invoice is owed more than it was for.
        $this->assertNumbers(['30', '170'], array_values($this->debt()->left));
        $this->assertSame($small->id, array_key_first($this->debt()->left));
        $this->paid($bank, '200');
        $this->assertNumbers(['0', '0', '0', '0'], [$this->debt()->debt(), $this->debt()->advance, ...array_values($this->debt()->left)]);
    }

    public function test_only_those_who_write_about_money_write_what_came_back_and_only_in_their_projects(): void
    {
        $cash = $this->account('Kassa', '1000', 'cash');
        $this->overpaid($cash);
        $form = route('cash.create', 'qaytarma');
        $said = ['advance' => "{$this->supplier->id}-{$this->project->id}", 'to_account_id' => $cash->id, 'amount' => '10', 'happened_on' => today()->format('Y-m-d')];
        foreach (array_keys($this->people) as $who) {
            $may = in_array($who, ['director', 'finance'], true);
            $this->switchTo($who)->get($form)->assertStatus($may ? 200 : 403);
            $this->post($form, [...$said, 'form_key' => $this->key()])->assertStatus($may ? 302 : 403);
        }
        $this->assertSame(2, MoneyOperation::where('kind', 'supplier_refund')->count());
        foreach (['', 'x', (string) $this->supplier->id] as $wrong) {
            $this->giveBack($cash, '10', ['advance' => $wrong])->assertSessionHasErrors('advance');
        }
        $this->giveBack($cash, '10', ['advance' => "999-{$this->project->id}"])->assertNotFound();
        $this->project->members()->detach($this->people['finance']);
        $this->switchTo('finance')->get($form)->assertRedirect(route('cash'));
        $this->giveBack($cash, '10')->assertNotFound();
        // It may come back after the project has been closed as well.
        $this->project->update(['status' => 'closed']);
        $this->switchTo('director')->post($form, [...$said, 'form_key' => $this->key()])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertSame(3, MoneyOperation::where('kind', 'supplier_refund')->count());
    }

    // Expenses

    public function test_an_unpaid_expense_is_a_debt_and_paying_it_does_not_repeat_it(): void
    {
        $bank = $this->account(balance: '1000');
        $expense = $this->spend('300');
        $this->assertNumbers(['300', '300', '0'], [$this->money()->expenses, $this->money()->debt, $this->money()->paid]);
        $this->get(route('expenses.show', $expense->id))->assertSee('Ödənilməyib');

        $pay = fn (string $amount) => $this->switchTo('finance')->post(route('expenses.pay', $expense->id), ['account_id' => $bank->id, 'amount' => $amount, 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key()]);
        $pay('301')->assertSessionHasErrors('amount');
        $pay('100')->assertSessionHasNoErrors();
        $this->assertNumbers(['300', '200', '100'], [$this->money()->expenses, $this->money()->debt, $this->money()->paid]);
        $this->get(route('expenses.show', $expense->id))->assertSee('Qismən ödənilib');
        $pay('200')->assertSessionHasNoErrors();
        $this->assertNumbers(['300', '0', '300'], [$this->money()->expenses, $this->money()->debt, $this->money()->paid]);
        $this->assertSame('700.00', $this->balance($bank));
        $pay('1')->assertSessionHasErrors('amount');
        $this->get(route('expenses.pay', $expense->id))->assertRedirect(route('expenses.show', $expense->id));
    }

    public function test_an_expense_paid_at_once_is_one_step(): void
    {
        $cash = $this->account('Kassa', '100', 'cash');
        $form = $this->expenseForm('101', ['account_id' => $cash->id]);
        $this->switchTo('finance')->post(route('expenses.create'), $form)->assertSessionHasErrors('amount');
        // Refused as a whole: no expense stays behind.
        $this->assertSame([0, 0], [Expense::count(), MoneyOperation::count()]);
        $this->post(route('expenses.create'), [...$form, 'amount' => '60', 'photo' => $this->picture()])->assertSessionHasNoErrors();
        $this->post(route('expenses.create'), [...$form, 'amount' => '60'])->assertSessionHas('warning');
        $this->assertSame([1, 1, '40.00'], [Expense::count(), MoneyOperation::count(), $this->balance($cash)]);
        $this->assertNumbers(['60', '0'], [$this->money()->expenses, $this->money()->debt]);
    }

    public function test_an_expense_is_cancelled_only_while_nothing_is_paid(): void
    {
        $expense = $this->spend('50', ['account_id' => $this->account()->id]);
        $cancel = fn (string $reason = 'Səhv') => $this->switchTo('finance')->post(route('expenses.cancel', $expense->id), ['reason' => $reason]);
        $cancel()->assertSessionHasErrors('project');
        $this->reverse(MoneyOperation::sole())->assertSessionHasNoErrors();
        $this->assertNumbers(['50', '50'], [$this->money()->expenses, $this->money()->debt]);
        $cancel('')->assertSessionHasErrorsIn('cancel', 'reason');
        $cancel()->assertSessionHasNoErrors();
        $this->assertNumbers(['0', '0'], [$this->money()->expenses, $this->money()->debt]);
        $cancel()->assertSessionHasErrors('project');
        $this->post(route('expenses.pay', $expense->id), ['account_id' => Account::first()->id, 'amount' => '1', 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key()])->assertSessionHasErrors('project');
        $this->get(route('expenses.show', $expense->id))->assertSee('Ləğv edilib')->assertDontSee('Ödəniş yaz');
    }

    public function test_the_paper_of_an_expense_may_come_later(): void
    {
        $expense = $this->spend('300', ['account_id' => $this->account()->id]);
        [$page, $url] = [route('expenses.show', $expense->id), route('expenses.attach', $expense->id)];
        $add = fn (string $name, string $who = 'finance') => $this->switchTo($who)->post($url, ['file' => $this->picture($name)]);
        $this->get($page)->assertOk()->assertSee('Faylı əlavə et');
        $add('Qəbz.jpg')->assertRedirect($page)->assertSessionHas('success', 'Fayl əlavə edildi.');
        // The button was pressed twice.
        $add('Qəbz.jpg')->assertRedirect($page)->assertSessionHas('warning', 'Bu fayl artıq əlavə edilib.');
        $this->assertStringContainsString("{$expense->title()}: fayl əlavə edildi: Qəbz.jpg", LogEntry::pluck('text')->implode("\n"));
        foreach ([[null, 'Fayl seçin.'], [$this->upload('qebz.docx', 'x'), 'Yalnız JPG, PNG və ya PDF faylı qəbul edilir.']] as [$file, $text]) {
            $this->from($page)->followingRedirects()->post($url, ['file' => $file])->assertOk()->assertSee($text);
        }
        // What is owed in a closed project is still paid, and its paper comes then.
        $this->project->update(['status' => 'closed']);
        $add('Akt.jpg', 'director')->assertRedirect($page)->assertSessionHas('success');
        $this->get($page)->assertSee('Qəbz.jpg')->assertSee('Akt.jpg');
        $this->project->update(['status' => 'active']);

        foreach (['manager', 'buyer'] as $who) {
            $this->switchTo($who)->get($page)->assertOk()->assertDontSee('Faylı əlavə et');
            $add('Başqa.jpg', $who)->assertForbidden();
        }
        // Meanwhile a colleague has cancelled it, and the form is not on the page any more.
        $this->reverse(MoneyOperation::sole())->assertSessionHasNoErrors();
        $this->post(route('expenses.cancel', $expense->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->from($page)->followingRedirects()->post($url, ['file' => $this->picture('Başqa.jpg')])->assertSee('Bu xərc ləğv edilib. Ona fayl əlavə edilmir.')->assertDontSee('Faylı əlavə et');
        $this->project->members()->detach($this->people['finance']);
        $add('Başqa.jpg')->assertNotFound();
        $this->assertSame(['Qəbz.jpg', 'Akt.jpg'], $expense->attachments()->pluck('original_name')->all());
    }

    public function test_an_expense_may_belong_to_a_line_of_its_own_project(): void
    {
        $line = $this->line('1', '1000', more: ['kind' => 'work', 'name' => 'Suvaq']);
        $foreign = $this->line('1', '5', project: $other = $this->makeProject('Gizli'));
        $this->switchTo('finance')->get(route('expenses.line', $this->project->id))->assertOk()->assertSee('Suvaq');
        $this->get(route('expenses.create', ['layihe' => $this->project->id, 'setir' => $line->id]))->assertOk()->assertSee('Suvaq');
        $this->assertSame($line->id, $this->spend('10', ['estimate_line_id' => $line->id])->estimate_line_id);
        $this->get(route('expenses.create', ['layihe' => $this->project->id, 'setir' => $foreign->id]))->assertNotFound();
        $this->post(route('expenses.create'), $this->expenseForm('10', ['estimate_line_id' => $foreign->id]))->assertSessionHasErrors('estimate_line_id');
        $this->post(route('expenses.create'), $this->expenseForm('10', ['project_id' => $other->id]))->assertNotFound();
        $this->get(route('expenses.line', $other->id))->assertNotFound();
        $this->assertSame(1, Expense::count());
    }

    public function test_only_the_director_adds_a_category(): void
    {
        $this->assertSame(['İş haqqı', 'Nəqliyyat', 'İcarə', 'Texnika', 'Alət', 'Rabitə', 'Yaşayış yeri', 'Subpodrat', 'Digər', 'Yanacaq', 'Operator'], ExpenseCategory::orderBy('id')->pluck('name')->all());
        $this->switchTo('finance')->get(route('expenses'))->assertDontSee('Yeni kateqoriya');
        $this->post(route('expenses.category'), ['name' => 'Sığorta'])->assertForbidden();
        $this->assertSaidIn('kateqoriya', '«Sığorta» kateqoriyası əlavə edildi.', $this->switchTo('director')->post(route('expenses.category'), ['name' => 'Sığorta'])->assertSessionHasNoErrors());
        $this->post(route('expenses.category'), ['name' => 'Sığorta'])->assertSessionHasErrors('name');
        $this->get(route('expenses.create', ['layihe' => $this->project->id]))->assertSee('Sığorta');
    }

    public function test_the_name_of_a_category_is_corrected_by_the_director(): void
    {
        $expense = $this->spend('10', ['category_id' => 8]);
        $rename = fn (string $name, string $who = 'director', string $id = '8') => $this->switchTo($who)->from(route('expenses'))->put(route('expenses.category'), ['category_id' => $id, 'new_name' => $name]);
        $this->switchTo('finance')->get(route('expenses'))->assertOk()->assertDontSee('Kateqoriyanın adını dəyiş');
        $rename('Podratçı', 'finance')->assertForbidden();
        $this->switchTo('director')->get(route('expenses'))->assertOk()->assertSee('Kateqoriyanın adını dəyiş');
        foreach ([['', '8', 'Bu xananı doldurun.'], ['Nəqliyyat', '8', 'Bu kateqoriya artıq var.'], ['Podratçı', '', 'Bu xananı doldurun.'], ['Podratçı', '999999999', 'Siyahıdan seçin.']] as [$name, $id, $text]) {
            $this->followingRedirects()->from(route('expenses'))->put(route('expenses.category'), ['category_id' => $id, 'new_name' => $name])->assertOk()->assertSee($text);
        }
        $this->assertSame(['Subpodrat', 0], [ExpenseCategory::find(8)->name, LogEntry::where('text', 'like', '%adı dəyişdirildi%')->count()]);

        $this->assertSaidIn('kateqoriya', '«Subpodratçı» adı yadda saxlanıldı.', $rename('Subpodratçı')->assertSessionHasNoErrors());
        // The second press changes nothing more.
        $rename('Subpodratçı')->assertSessionHasNoErrors();
        $this->assertSame(['Xərc kateqoriyasının adı dəyişdirildi: Subpodrat → Subpodratçı'], LogEntry::where('text', 'like', '%adı dəyişdirildi%')->pluck('text')->all());
        $this->get(route('expenses.show', $expense->id))->assertSee('Subpodratçı, Usta Əli');
        $this->assertSame(11, ExpenseCategory::count());
    }

    public function test_an_expense_of_a_foreign_project_does_not_exist(): void
    {
        $other = $this->makeProject('Gizli');
        $other->members()->attach($this->people['finance']);
        $expense = $this->spend('77', ['project_id' => $other->id, 'payee' => 'Gizli usta', 'photo' => $this->picture(), 'account_id' => $this->account()->id]);
        $payment = MoneyOperation::sole();
        foreach (['manager', 'buyer'] as $who) {
            $this->switchTo($who)->get(route('expenses.show', $expense->id))->assertNotFound();
            $this->get(route('payments.show', $payment->id))->assertNotFound();
            $this->get(route('files.show', $expense->attachments()->sole()->id))->assertNotFound();
            $this->get(route('expenses'))->assertDontSee('Gizli usta');
            $this->get(route('payments'))->assertDontSee('Gizli usta');
        }
        // The balance has to add up for everyone who sees the cash, but whose money it was is not said.
        $this->switchTo('buyer')->get(route('cash'))->assertOk()->assertSee('Başqa layihə')->assertDontSee('Gizli')->assertSee('77,00');
        $other->members()->detach($this->people['finance']);
        $this->reverse($payment)->assertNotFound();
        $this->switchTo('finance')->post(route('expenses.cancel', $expense->id), ['reason' => 'x'])->assertNotFound();
        $this->post(route('expenses.pay', $expense->id), [])->assertNotFound();
    }

    // The cash box and the bank

    public function test_a_transfer_changes_two_balances_and_is_no_expense(): void
    {
        [$bank, $cash] = [$this->account(balance: '2000'), $this->account('Kassa', '100', 'cash')];
        $this->operate('kocurme', ['from_account_id' => $bank->id, 'to_account_id' => $cash->id, 'amount' => '500'])->assertSessionHasNoErrors();
        $this->assertSame(['1500.00', '600.00'], [$this->balance($bank), $this->balance($cash)]);
        $this->assertNumbers(['0', '0', '0'], [$this->money()->expenses, $this->money()->paid, $this->money()->debt]);
        $rows = Cash::report(today()->format('Y-m-d'), today()->format('Y-m-d'));
        $this->assertNumbers(['0', '0', '500', '500', '2100'], [Cash::total($rows)['income'], Cash::total($rows)['paid'], Cash::total($rows)['in'], Cash::total($rows)['out'], Cash::total($rows)['end']]);
        $this->operate('kocurme', ['from_account_id' => $bank->id, 'to_account_id' => $bank->id])->assertSessionHasErrors('to_account_id');
        $this->operate('kocurme', ['from_account_id' => $bank->id, 'to_account_id' => "+{$bank->id}"])->assertSessionHasErrors('to_account_id');
    }

    public function test_the_sign_says_whether_the_money_came_or_went(): void
    {
        [$bank, $cash] = [$this->account(), $this->account('Kassa', '100', 'cash')];
        $this->income($bank, '700');
        $this->spend('77', ['account_id' => $bank->id]);
        $this->operate('kocurme', ['from_account_id' => $bank->id, 'to_account_id' => $cash->id, 'amount' => '500'])->assertSessionHasNoErrors();
        $sums = function (?Account $account = null): array {
            preg_match_all('~data-l="Məbləğ, AZN">([^<]*)<~u', $this->get(route('cash', array_filter(['hesab' => $account?->id])))->assertOk()->getContent(), $found);

            return $found[1];
        };
        $this->assertSame(['−500,00', '−77,00', '+700,00'], $sums($bank));
        $this->assertSame(['+500,00'], $sums($cash));
        // For the company a transfer is neither.
        $this->assertSame(['500,00', '−77,00', '+700,00'], $sums());
    }

    public function test_the_cash_box_cannot_pay_more_than_it_has(): void
    {
        $this->invoice([[$this->line('1', '1000'), '100', '10']]);
        $cash = $this->account('Kassa', '100', 'cash');
        $this->pay($cash, '101')->assertSessionHasErrors('amount');
        $this->operate('kocurme', ['from_account_id' => $cash->id, 'to_account_id' => $this->account()->id, 'amount' => '100.01'])->assertSessionHasErrors('amount');
        $this->operate('duzelis', ['account_id' => $cash->id, 'direction' => 'down', 'amount' => '101', 'reason' => 'Sayım'])->assertSessionHasErrors('amount');
        $this->assertSame(['100.00', 0], [$this->balance($cash), MoneyOperation::count()]);
        $this->paid($cash, '100');
        $this->assertSame('0.00', $this->balance($cash));
        $this->pay($cash, '0.01')->assertSessionHasErrors('amount');
    }

    public function test_the_cash_box_never_goes_below_zero_on_any_past_day(): void
    {
        $day = fn (int $ago) => ['happened_on' => today()->subDays($ago)->format('Y-m-d')];
        $cash = $this->account('Kassa', '100', 'cash', daysAgo: 10);
        $this->invoice([[$this->line('1', '1000'), '100', '10']]);
        $this->income($cash, '500', $day(3))->assertSessionHasNoErrors();
        // Five days ago there were only 100.
        $this->pay($cash, '200', more: $day(5))->assertSessionHasErrors('amount');
        $this->paid($cash, '550', more: $day(2));
        // 100 were there, but 50 of them have left since.
        $this->pay($cash, '60', more: $day(5))->assertSessionHasErrors('amount');
        $this->paid($cash, '50', more: $day(5));
        $this->assertSame('0.00', $this->balance($cash));
        // The income has been spent, so it cannot be taken back.
        $income = MoneyOperation::where('kind', 'customer_income')->sole();
        $this->reverse($income)->assertSessionHasErrorsIn("geri{$income->id}", 'reason');
        $this->assertSame(0, MoneyOperation::whereNotNull('reverses_id')->count());
    }

    public function test_nothing_happens_before_the_account_was_opened_or_after_today(): void
    {
        $cash = $this->account('Kassa', '100', 'cash', daysAgo: 5);
        $this->income($cash, '10', ['happened_on' => today()->subDays(6)->format('Y-m-d')])->assertSessionHasErrors('happened_on');
        $this->income($cash, '10', ['happened_on' => today()->addDay()->format('Y-m-d')])->assertSessionHasErrors('happened_on');
        $this->income($cash, '10', ['happened_on' => today()->subDays(5)->format('Y-m-d')])->assertSessionHasNoErrors();
        $this->assertSame('110.00', $this->balance($cash));
        // The form of an expense calls the day differently, and the refusal stands at it.
        $this->from(route('expenses.create', ['layihe' => $this->project->id]))->followingRedirects()
            ->post(route('expenses.create'), $this->expenseForm('10', ['account_id' => $cash->id, 'spent_on' => today()->subDays(6)->format('Y-m-d')]))->assertSee('tarixindən aparılır');
        $this->assertSame(0, Expense::count());
    }

    public function test_the_bank_only_warns(): void
    {
        $day = fn (int $ago) => ['happened_on' => today()->subDays($ago)->format('Y-m-d')];
        $this->invoice([[$this->line('1', '1000'), '100', '10']]);
        $bank = $this->account(balance: '100');
        $this->pay($bank, '60')->assertSessionHas('success')->assertSessionMissing('warning');
        $this->pay($bank, '60')->assertSessionHas('success')->assertSessionHas('warning');
        $this->assertSame('-20.00', $this->balance($bank));
        // Taking an income back can do the same.
        $this->income($bank, '520', $day(1))->assertSessionHas('success')->assertSessionMissing('warning');
        $this->pay($bank, '500')->assertSessionMissing('warning');
        $this->assertSaidIn('emeliyyatlar', 'hesabında qalıq mənfiyə düşür', $this->reverse(MoneyOperation::where('kind', 'customer_income')->sole())->assertSessionHas('success')->assertSessionHas('warning'));
        $this->assertSame('-520.00', $this->balance($bank));
        // There is enough today, but five days ago there was not.
        $other = $this->account('Kapital', '100');
        $this->income($other, '500', $day(1))->assertSessionMissing('warning');
        $this->pay($other, '300', more: $day(5))->assertSessionHas('warning', fn (string $text) => str_contains($text, '-200,00'));
        $this->assertSame('300.00', $this->balance($other));
    }

    public function test_a_correction_needs_a_reason_and_works_both_ways(): void
    {
        $cash = $this->account('Kassa', '100', 'cash');
        $this->operate('duzelis', ['account_id' => $cash->id, 'direction' => 'up', 'amount' => '5', 'reason' => ' '])->assertSessionHasErrors('reason');
        $this->operate('duzelis', ['account_id' => $cash->id, 'direction' => 'yox', 'amount' => '5', 'reason' => 'Sayım'])->assertSessionHasErrors('direction');
        $this->operate('duzelis', ['account_id' => $cash->id, 'direction' => 'up', 'amount' => '5', 'reason' => 'Sayım'])->assertSessionHasNoErrors();
        $this->operate('duzelis', ['account_id' => $cash->id, 'direction' => 'down', 'amount' => '25', 'reason' => 'Sayım'])->assertSessionHasNoErrors();
        $this->assertSame('80.00', $this->balance($cash));
        $this->assertNumbers(['0', '0'], [$this->money()->expenses, $this->money()->paid]);
    }

    public function test_income_and_a_new_account_are_written_once(): void
    {
        $form = ['name' => 'Ofis kassası', 'kind' => 'cash', 'opening_balance' => '0', 'opened_on' => today()->format('Y-m-d'), 'form_key' => $this->key()];
        $this->switchTo('finance')->get(route('cash.create', 'daxilolma'))->assertRedirect(route('cash.account'));
        $this->post(route('cash.account'), $form)->assertSessionHas('success');
        $this->post(route('cash.account'), $form)->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->post(route('cash.account'), [...$form, 'form_key' => $this->key()])->assertSessionHasErrors('name');
        foreach (['', 'x'] as $key) {
            $this->post(route('cash.account'), [...$form, 'name' => 'Seyf', 'form_key' => $key])->assertSessionHasErrors('form_key');
        }
        $this->get(route('cash.create', 'kocurme'))->assertRedirect(route('cash.account'));
        $key = $this->key();
        $this->income(Account::sole(), '100', ['form_key' => $key])->assertSessionHas('success');
        $this->income(Account::sole(), '100', ['form_key' => $key])->assertSessionHas('warning');
        $this->assertSame('100.00', $this->balance(Account::sole()));
        $this->income(Account::sole(), '100', ['project_id' => $this->makeProject('Gizli')->id])->assertSessionHasErrors('project_id');
    }

    public function test_the_name_of_an_account_is_corrected(): void
    {
        [$bank, $other] = [$this->account('Kapitl', '100'), $this->account('Rabitə')];
        $this->income($bank, '10')->assertSessionHasNoErrors();
        [$page, $url] = [route('cash', ['hesab' => $bank->id]), route('cash.rename', $bank->id)];
        $rename = fn (string $name, string $who = 'finance') => $this->switchTo($who)->from($page)->put($url, ['name' => $name]);
        $this->switchTo('finance')->get($page)->assertOk()->assertSee('Hesabın adını dəyiş');
        $this->get(route('cash'))->assertOk()->assertDontSee('Hesabın adını dəyiş');
        foreach (['' => 'Bu xananı doldurun.', 'Rabitə' => 'Belə adlı hesab artıq var.'] as $name => $text) {
            $this->from($page)->followingRedirects()->put($url, ['name' => $name])->assertOk()->assertSee($text);
        }
        foreach (['buyer' => 200, 'manager' => 403] as $who => $status) {
            $this->switchTo($who)->get($page)->assertStatus($status)->assertDontSee('Hesabın adını dəyiş');
            $rename('Kapital', $who)->assertForbidden();
        }
        $this->assertSame('Kapitl', $bank->refresh()->name);

        $this->assertSaidIn('emeliyyatlar', '«Kapital» adı yadda saxlanıldı.', $rename('Kapital')->assertSessionHasNoErrors());
        $rename('Kapital', 'director')->assertSessionHasNoErrors();
        $this->assertSame(['Hesabın adı dəyişdirildi: Kapitl → Kapital'], LogEntry::where('text', 'like', '%adı dəyişdirildi%')->pluck('text')->all());
        // Nothing else about it has moved, and the operations written before call it by its new name.
        $this->assertSame(['110.00', 'Rabitə'], [$this->balance($bank), $other->refresh()->name]);
        $this->get($page)->assertSee('Əməliyyatlar: Kapital')->assertDontSee('Kapitl');
        $this->put(route('cash.rename', 0), ['name' => 'Yox'])->assertNotFound();
    }

    public function test_who_sees_and_who_writes_the_cash(): void
    {
        $cash = $this->account('Kassa', '100', 'cash');
        $this->income($cash, '10');
        $operation = MoneyOperation::sole();
        foreach (array_keys($this->people) as $who) {
            $this->switchTo($who);
            foreach ([route('cash'), route('cash.report'), route('cash.excel')] as $page) {
                $this->get($page)->assertStatus(in_array($who, ['director', 'finance', 'buyer'], true) ? 200 : 403);
            }
            if (! in_array($who, ['director', 'finance'], true)) {
                foreach ([route('cash.account'), route('cash.create', 'daxilolma')] as $page) {
                    $this->get($page)->assertForbidden();
                }
                foreach ([route('cash.account'), route('cash.create', 'daxilolma'), route('cash.create', 'kocurme'), route('cash.create', 'duzelis'), route('cash.reverse', $operation->id)] as $page) {
                    $this->post($page, ['reason' => 'x'])->assertForbidden();
                }
            }
        }
        $this->switchTo('buyer')->get(route('cash'))->assertDontSee('Daxilolma yaz')->assertDontSee('Geri al');
        $this->switchTo('director')->get(route('cash'))->assertSee('Daxilolma yaz')->assertSee('Geri al');
        $this->assertSame(['110.00', 1], [$this->balance($cash), MoneyOperation::count()]);
    }

    // The report

    public function test_the_report_for_a_period_and_its_excel(): void
    {
        $day = fn (int $ago) => ['happened_on' => today()->subDays($ago)->format('Y-m-d')];
        $bank = $this->account('Bank', '1000', daysAgo: 20);
        $cash = $this->account('=1+1', '50', 'cash', daysAgo: 20);
        $this->invoice([[$this->line('1', '1000'), '100', '10']]);
        $this->income($bank, '300', $day(15));
        $this->income($bank, '700.10', $day(8));
        $this->paid($bank, '200', more: $day(7));
        $this->operate('kocurme', ['from_account_id' => $bank->id, 'to_account_id' => $cash->id, 'amount' => '100', ...$day(6)]);
        $this->spend('30', ['account_id' => $cash->id, 'spent_on' => $day(5)['happened_on']]);
        $this->operate('duzelis', ['account_id' => $cash->id, 'direction' => 'down', 'amount' => '1', 'reason' => 'Sayım', ...$day(4)]);
        $this->income($bank, '999', $day(1));
        // Turned back today: it leaves the income of today, not of the day it was written for.
        $this->reverse(MoneyOperation::where('amount', '300')->sole());

        $rows = Cash::report($day(10)['happened_on'], $day(3)['happened_on'])->keyBy('name');
        $this->assertNumbers(['1300', '700.1', '200', '0', '100', '0', '1700.1'], array_values(array_diff_key($rows['Bank'], ['name' => 0])));
        $this->assertNumbers(['50', '0', '30', '100', '0', '-1', '119'], array_values(array_diff_key($rows['=1+1'], ['name' => 0])));
        $this->assertNumbers(['699'], [Cash::report($day(2)['happened_on'], $day(0)['happened_on'])[0]['income']]);
        $this->assertSame([], Cash::report($day(30)['happened_on'], $day(21)['happened_on'])->all());

        $period = ['bas' => $day(10)['happened_on'], 'son' => $day(3)['happened_on']];
        $this->switchTo('finance')->get(route('cash.report', $period))->assertOk()->assertSee(azn('1700.10'))->assertSee(azn('1819.10'));
        $file = $this->tempFile();
        file_put_contents($file, $this->get(route('cash.excel', $period))->assertOk()->streamedContent());
        $sheet = IOFactory::load($file)->getActiveSheet();
        $this->assertSame(['Hesab', 'Əvvəlki qalıq', 'Son qalıq'], [$sheet->getCell('A4')->getValue(), $sheet->getCell('B4')->getValue(), $sheet->getCell('H4')->getValue()]);
        $this->assertEquals(['Bank', 1300, 700.1, 200, 0, 100, 0, 1700.1], $sheet->rangeToArray('A5:H5', null, false, false)[0]);
        $this->assertEquals(['Cəmi', 1350, 700.1, 230, 100, 100, -1, 1819.1], $sheet->rangeToArray('A7:H7', null, false, false)[0]);
        // A name that looks like a formula stays a text.
        $this->assertSame(['=1+1', DataType::TYPE_STRING], [$sheet->getCell('A6')->getValue(), $sheet->getCell('A6')->getDataType()]);

        $this->get(route('cash.report', ['bas' => $period['son'], 'son' => $period['bas']]))->assertOk()->assertSee('əvvəlindən tez ola bilməz');
        $this->get(route('cash.report', ['bas' => 'abc', 'son' => 'abc']))->assertOk()->assertSee('Tarix düzgün deyil');
        $this->get(route('cash.excel', ['bas' => 'abc']))->assertRedirect();
        $this->get(route('cash.report'))->assertOk()->assertSee('value="'.today()->startOfMonth()->format('Y-m-d').'"', false);
    }

    /** Whatever is written and in whatever order, the balances and the report agree with a simple count. */
    public function test_balances_agree_with_the_report_after_many_operations(): void
    {
        mt_srand(4);
        [$bank, $cash] = [$this->account(balance: '1000'), $this->account('Kassa', '300', 'cash')];
        $this->switchTo('finance');
        $expected = [$bank->id => 100000, $cash->id => 30000];
        for ($i = 0; $i < 40; $i++) {
            [$form, $unit, $ends] = match (mt_rand(0, 3)) {
                0 => ['daxilolma', mt_rand(1, 20000), ['project_id' => $this->project->id, 'purpose' => 'part', 'to_account_id' => mt_rand(0, 1) ? $bank->id : $cash->id]],
                1 => ['kocurme', mt_rand(1, 30000), ['from_account_id' => $bank->id, 'to_account_id' => $cash->id]],
                2 => ['kocurme', mt_rand(1, 30000), ['from_account_id' => $cash->id, 'to_account_id' => $bank->id]],
                3 => ['duzelis', mt_rand(1, 9000), ['account_id' => $cash->id, 'direction' => 'down', 'reason' => 'Sayım']],
            };
            $before = MoneyOperation::count();
            $this->post(route('cash.create', $form), [...$ends, 'amount' => sprintf('%d.%02d', intdiv($unit, 100), $unit % 100), 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key()]);
            $from = $ends['from_account_id'] ?? $ends['account_id'] ?? null;
            $allowed = $from !== $cash->id || $expected[$cash->id] >= $unit;
            $this->assertSame($allowed ? 1 : 0, MoneyOperation::count() - $before);
            if ($allowed) {
                $expected[$from] = ($expected[$from] ?? 0) - $unit;
                $expected[$ends['to_account_id'] ?? 0] = ($expected[$ends['to_account_id'] ?? 0] ?? 0) + $unit;
            }
        }
        $ends = Cash::report(today()->subDays(3)->format('Y-m-d'), today()->format('Y-m-d'))->pluck('end')->map(fn ($end) => (string) $end)->all();
        $this->assertSame([sprintf('%.2f', $expected[$bank->id] / 100), sprintf('%.2f', $expected[$cash->id] / 100)], $ends);
        $this->assertSame($ends, [$this->balance($bank), $this->balance($cash)]);
    }

    // The money of a project

    public function test_the_sums_of_a_project_are_separate(): void
    {
        $line = $this->line('1', '1000');
        $this->bring($line, '100', '12');
        $this->invoice([[$line, '100', '12']]);
        $this->move($line, 'ver', '60')->assertSessionHasNoErrors();
        $this->useOnSite($line, '60');
        $this->spend('300');
        $this->paid($this->account(), '500');
        $money = $this->money();
        // Bought 1 200, used 720 and 300 more spent, paid 500, owed 1 000, on hand 480.
        $this->assertNumbers(['1200', '1020', '500', '1000', '480', '0'], [$money->invoiced, $money->cost(), $money->paid, $money->debt, $money->stockValue(), $money->advance]);
        $page = $this->switchTo('director')->get(route('projects.show', $this->project->id))->assertOk();
        foreach (['1200', '1020', '480'] as $sum) {
            $page->assertSee(azn($sum).' AZN');
        }
        $this->assertStringContainsString('Təchizatçılar 500,00 700,00 Ustalar və texnika 0,00 0,00 Əlavə xərclər 0,00 300,00 Cəmi 500,00 1 000,00', $this->said($page));
        // Finance sees the documents it works with, but neither the cost nor the average price of the stock.
        $this->switchTo('finance')->get(route('projects.show', $this->project->id))->assertSee(azn('1200').' AZN')->assertDontSee('Faktiki maya dəyəri')->assertDontSee(azn('1020'))->assertDontSee(azn('480'));
        $this->switchTo('foreman')->get(route('projects.show', $this->project->id))->assertDontSee('<h2>Maliyyə</h2>', false)->assertDontSee(azn('1200'));
    }

    public function test_an_unknown_price_is_said_and_not_counted_as_zero(): void
    {
        [$known, $unknown] = [$this->line('1', '1000'), $this->line('2', '1000')];
        $this->bring($unknown, '10');
        $this->move($unknown, 'ver', '4')->assertSessionHasNoErrors();
        $this->useOnSite($unknown, '4');
        $this->assertNumbers(['unknown', 'unknown'], [$this->money()->cost(), $this->money()->stockValue()]);
        $this->bring($known, '10', '5');
        $this->move($known, 'ver', '2')->assertSessionHasNoErrors();
        $this->useOnSite($known, '2');
        $this->assertNumbers(['10', '40'], [$this->money()->cost(), $this->money()->stockValue()]);
        $this->assertSame([1, 1], [$this->money()->usedUnknown(), $this->money()->stockUnknown()]);
        $this->switchTo('director')->get(route('projects.show', $this->project->id))->assertSee('Natamam hesab');
        // Once a part of it has a price, the rest is counted by that price, and it is still said.
        $this->bring($unknown, '10', '3');
        $this->assertNumbers(['22', '88'], [$this->money()->cost(), $this->money()->stockValue()]);
        $this->assertSame([1, 1], [$this->money()->usedUnknown(), $this->money()->stockUnknown()]);
    }

    public function test_the_customers_material_makes_neither_debt_nor_cost(): void
    {
        $line = $this->line('1', '1000');
        $this->bring($line, '20', source: 'customer');
        $this->move($line, 'ver', '10', ['owner' => 'customer'])->assertSessionHasNoErrors();
        $this->useOnSite($line, '10', 'customer');
        $this->assertNumbers(['0', '0', '0', '0', '0'], [$this->money()->invoiced, $this->money()->cost(), $this->money()->paid, $this->money()->debt, $this->money()->stockValue()]);
        $this->assertSame([], Debts::load([$this->project->id]));
    }

    public function test_money_of_a_closed_project(): void
    {
        $expense = $this->spend('100');
        $bank = $this->account(balance: '1000');
        $this->project->update(['status' => 'closed']);
        $this->switchTo('finance')->post(route('expenses.create'), $this->expenseForm('10'))->assertRedirect(route('projects.show', $this->project->id));
        $this->post(route('expenses.cancel', $expense->id), ['reason' => 'x'])->assertSessionHasErrors('project');
        $this->assertSame(1, Expense::whereNull('cancelled_at')->count());
        // What is owed can still be paid, and the customer can still pay.
        $this->post(route('expenses.pay', $expense->id), ['account_id' => $bank->id, 'amount' => '100', 'happened_on' => today()->format('Y-m-d'), 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->income($bank, '50')->assertSessionHasNoErrors();
        $this->assertSame('950.00', $this->balance($bank));
        // No invoice will ever come to use up an advance.
        $this->get(route('payments.create', ['techizatci' => $this->supplier->id]))->assertOk()->assertDontSee($this->project->title());
        $this->pay($bank, '10', more: ['advance_project_id' => $this->project->id])->assertSessionHasErrors('advance_project_id');
        $this->assertSame('950.00', $this->balance($bank));
    }

    public function test_the_journal_names_the_documents_without_sums(): void
    {
        $this->invoice([[$this->line('1', '1000'), '10', '11.11']]);
        $bank = $this->account(balance: '5000');
        $this->paid($bank, '22.22');
        $this->spend('33.33');
        $this->income($bank, '44.44');
        $this->operate('duzelis', ['account_id' => $bank->id, 'direction' => 'down', 'amount' => '55.55', 'reason' => 'Komissiya']);
        $texts = LogEntry::pluck('text')->implode("\n");
        foreach (['İnvoys № ', 'Ödəniş № ', 'Xərc № ', 'Sifarişçidən daxilolma: Bank', 'Qalığın düzəlişi: Bank. Səbəb: Komissiya'] as $said) {
            $this->assertStringContainsString($said, $texts);
        }
        // Numbers of the documents may be any, so they are left out of the search.
        foreach (['11.11', '11,11', '111', '22', '33', '44', '55'] as $sum) {
            $this->assertStringNotContainsString($sum, preg_replace('/INV-\w+|№ \d+/u', '', $texts));
        }
    }

    /** An invoice of 1 000 is paid. Then 500 go to the supplier in advance, and it gives them back. */
    public function test_an_advance_that_has_come_back_is_not_turned_back_as_well_although_the_supplier_was_paid_for_something_else(): void
    {
        $bank = $this->account(balance: '10000');
        $line = $this->line('1', '1000');
        $this->bring($line, '100', '10');
        $this->invoice([[$line, '100', '10']]);
        $this->paid($bank, '1000');
        $advance = $this->paid($bank, '500', more: ['advance_project_id' => $this->project->id]);
        $this->giveBack($bank, '500')->assertSessionHasNoErrors();
        // 10 000 less the 1 000 that were really paid.
        $this->assertSame(['9000.00', '0.00', '0.00'], [$this->balance($bank), (string) $this->debt()->debt(), (string) $this->debt()->advance]);

        // A colleague sees the payment and thinks that nobody has written yet that its money is here again.
        $answer = $this->reverse($advance, 'Təchizatçı qaytarıb');
        $this->assertSame(['9000.00', '0.00'], [$this->balance($bank), (string) $this->debt()->debt()], 'The 500 are in the bank twice, and the invoice that was paid is owed again.');
        $answer->assertSessionHasErrorsIn("geri{$advance->id}", ['reason' => 'Təchizatçı bu pulun bir hissəsini artıq qaytarıb. Əvvəlcə qaytarılan pulu geri alın.']);
    }

    /** Money for goods comes from a supplier whose return the storekeeper has not written yet. Another supplier has an advance. */
    public function test_the_form_for_money_that_came_back_does_not_put_another_supplier_in_and_says_why_the_right_one_is_missing(): void
    {
        $bank = $this->account();
        $line = $this->line('1', '1000');
        $this->bring($line, '100', '10');
        $this->invoice([[$line, '100', '10']]);
        $this->paid($bank, '1000');
        $other = Supplier::create(['name' => 'Beton MMC']);
        $this->paid($bank, '300', more: ['supplier_id' => $other->id, 'advance_project_id' => $this->project->id]);

        $page = $this->switchTo('finance')->get(route('cash.create', 'qaytarma'))->assertOk();
        $this->assertStringNotContainsString('Metal MMC', $said = $this->said($page));
        $this->assertDoesNotMatchRegularExpression('/<option value="'.$other->id.'-'.$this->project->id.'"\s+selected/', $page->getContent(), 'Beton MMC is chosen already, although it has given nothing back.');
        // Without any advance the site says it. With somebody else's it has to be said as well.
        $this->assertStringContainsString('əvvəlcə anbarda onun qaytarılması yazılmalıdır', $said, 'Nobody tells why Metal MMC is not in the list and what to do.');
    }

    /** The goods never came, and the whole advance is here again. */
    public function test_the_card_of_a_supplier_does_not_say_that_there_has_been_nothing_when_an_advance_went_and_came_back(): void
    {
        $bank = $this->account();
        $this->paid($bank, '500', more: ['advance_project_id' => $this->project->id]);
        $this->giveBack($bank, '500')->assertSessionHasNoErrors();
        $said = $this->said($this->get(route('suppliers.show', $this->supplier->id))->assertOk());
        $this->assertStringContainsString('−500,00 AZN', $said);
        $this->assertStringNotContainsString('hələ hesablaşma yoxdur', $said, 'The card says that nothing has been settled yet, right above the payment and the money that came back.');
    }

    /** Whoever comes in the same moment reads at the field that the name is taken, as somebody who comes a moment later does. */
    public function test_a_name_that_somebody_else_has_just_given_is_refused_at_its_field_and_not_by_a_broken_page(): void
    {
        [$bank, $cash] = [$this->account(), $this->account('Kassa', '10', 'cash')];
        [$one, $two] = ExpenseCategory::orderBy('id')->take(2)->get()->all();
        $checked = fn (string $table) => 'select count(*) as "aggregate" from "'.$table.'" where "name"';
        // The session keeps the refusals as they are sent, or as a list.
        $answer = fn (TestResponse $page, string $field) => [$page->getStatusCode(), is_array($wrong = session('errors')) ? data_get($wrong, "default.messages.{$field}.0") : $wrong?->first($field)];

        $this->switchTo('finance');
        $this->meanwhile(fn () => DB::table('accounts')->where('id', $cash->id)->update(['name' => 'Kapital']), $checked('accounts'));
        $said['account'] = $answer($this->put(route('cash.rename', $bank->id), ['name' => 'Kapital']), 'name');
        $this->switchTo('director');
        $this->meanwhile(fn () => DB::table('expense_categories')->where('id', $two->id)->update(['name' => 'Yeni ad']), $checked('expense_categories'));
        $said['category'] = $answer($this->put(route('expenses.category'), ['category_id' => $one->id, 'new_name' => 'Yeni ad']), 'new_name');

        $this->assertSame(['Bank', 'Kapital', 'Yeni ad'], [$bank->refresh()->name, $cash->refresh()->name, $two->refresh()->name], 'The other person has not acted.');
        $this->assertSame(['account' => [302, 'Belə adlı hesab artıq var.'], 'category' => [302, 'Bu kateqoriya artıq var.']], $said);
    }
}
