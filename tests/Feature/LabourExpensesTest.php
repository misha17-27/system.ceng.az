<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\LogEntry;
use App\Models\MoneyOperation;
use App\Models\Project;
use App\Support\Labour\Deals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Wages used to be written as expenses. Now a master is paid by his terms, and an expense is left for somebody who has none. */
class LabourExpensesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    private const WAGES = 1;

    private const TRANSPORT = 2;

    private const TOOLS = 5;

    private Account $cash;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 10:00');
        $this->buildProject();
        $this->cash = $this->account('Kassa', '10000', 'cash');
    }

    /** "Xərci yaz" as finance presses it: "whom" is there only after the question. */
    private function writes(array $more = []): TestResponse
    {
        $form = array_diff_key($this->expenseForm('500'), ['whom' => 0]);

        return $this->switchTo('finance')->from($this->page())->post(route('expenses.create'), [...$form, ...$more]);
    }

    private function bridge(): Project
    {
        $bridge = $this->makeProject('Körpü');
        $bridge->members()->attach($this->people['foreman']);

        return $bridge;
    }

    private function page(): string
    {
        return route('expenses.create', ['layihe' => $this->project->id]);
    }

    /** @return array<string, string> what stands in the fields of a form */
    private static function fields(TestResponse $page): array
    {
        $html = $page->assertOk()->getContent();
        preg_match_all('/<input[^>]*name="(\w+)"[^>]*value="([^"]*)"/', $html, $inputs, PREG_SET_ORDER);
        preg_match_all('/<select[^>]*name="(\w+)".*?<\/select>/s', $html, $lists, PREG_SET_ORDER);
        $chosen = fn (string $list) => preg_match('/<option value="([^"]*)"\s+selected/', $list, $found) ? $found[1] : '';

        return array_column($inputs, 2, 1) + array_combine(array_column($lists, 1), array_map(fn (array $one) => $chosen($one[0]), $lists));
    }

    public function test_whose_money_it_is_comes_with_everything_that_was_typed(): void
    {
        $elshan = $this->deal($this->performer('Elşən', more: ['speciality' => 'suvaqçı', 'phone' => '050 123 45 67']), 'fixed', '440');
        $there = $this->deal('Vaqif', 'day', '35', project: $this->bridge());
        // The page does not ask before it knows what the money is for, but it says where a master is paid.
        $this->switchTo('finance')->get($this->page())->assertOk()->assertDontSee('Bu pul kimin üçündür?')->assertSee('Layihədə işləyən ustaya və ya texnikanın sahibinə verilən pul')->assertSee(route('payments.create'));

        $typed = ['payee' => 'Elşən', 'amount' => '1 500,50', 'spent_on' => '2026-12-27', 'account_id' => $this->cash->id];
        $this->writes($typed)->assertRedirect($this->page())->assertSessionHasErrors('whom');
        $this->writes($typed);
        $page = $this->get($this->page());
        $said = $this->said($page);
        $this->assertStringContainsString('Bu pul kimin üçündür? Seçin Elşən, usta, suvaqçı, 050 123 45 67 Siyahıda yoxdur, birdəfəlik iş', $said);
        $this->assertStringContainsString('Bu layihədə ustalarla və ya texnika sahibləri ilə razılaşma var. Pul onlardan birinindirsə, onu seçin: onun ödənişi açılacaq. Siyahıda yoxdursa, sonuncu sətri seçin.', $said);
        $this->assertSame(['payee' => 'Elşən', 'amount' => '1 500,50', 'spent_on' => '2026-12-27', 'category_id' => '1', 'whom' => '', 'account_id' => (string) $this->cash->id], array_diff_key(self::fields($page), ['_token' => 0, 'form_key' => 0, 'project_id' => 0, 'estimate_line_id' => 0, 'q' => 0]));
        // A slip of the pen comes together with the question, and the answer stays when it is corrected.
        $this->writes(['amount' => 'min'])->assertSessionHasErrors(['whom', 'amount']);
        $this->writes(['amount' => 'min', 'whom' => $elshan->performer_id])->assertSessionHasErrors('amount')->assertSessionDoesntHaveErrors('whom');
        $this->writes(['amount' => 'min', 'whom' => $elshan->performer_id]);
        $this->assertSame((string) $elshan->performer_id, self::fields($this->get($this->page()))['whom']);
        // Somebody who works elsewhere is no answer here, and neither is anything else that was never in the list.
        foreach ([(string) $there->performer_id, '999999999', '-1', 'yox', '1.0'] as $wrong) {
            $this->writes(['whom' => $wrong])->assertSessionHasErrors(['whom' => 'Siyahıdan seçin.']);
        }
        $this->assertSame([0, 0], [Expense::count(), MoneyOperation::count()]);
    }

    /** The payment opens with the sum, the day and the account, and nothing is written before it is looked through. */
    public function test_money_for_a_master_becomes_his_payment(): void
    {
        $deal = $this->deal('Elşən', 'fixed', '440');
        $this->accrue($deal, who: 'director');
        $form = route('payments.create', ['usta' => $deal->performer_id, 'layihe' => $this->project->id]);
        $this->writes(['whom' => $deal->performer_id, 'amount' => '400', 'spent_on' => '2026-12-27', 'account_id' => $this->cash->id])->assertRedirect($form)->assertSessionHasNoErrors();
        $page = $this->get($form)->assertSee('Elşən bu layihədə razılaşma ilə işləyir, ona görə bu pul xərc kimi yazılmır. Məbləği, tarixi və hesabı yoxlayın, sonra “Ödənişi yaz” düyməsini basın.');
        $fields = self::fields($page);
        $this->assertSame(['400', '2026-12-27', (string) $this->cash->id], [$fields['amount'], $fields['happened_on'], $fields['account_id']]);
        $this->assertSame([0, 0], [Expense::count(), MoneyOperation::count()]);
        $this->post($form, $fields)->assertSessionHasNoErrors();
        $this->assertSame([0, '2026-12-27', ['440.00', '400.00', '40.00', '0.00']], [Expense::count(), MoneyOperation::latest('id')->first()->happened_on->format('Y-m-d'), $this->owed($deal)]);

        // More than is owed: the page asks about the advance at once. A browser gives no file away twice, so he is told of it.
        $this->writes(['whom' => $deal->performer_id, 'amount' => '100', 'account_id' => $this->cash->id, 'photo' => $this->picture()]);
        $this->get($form)->assertSee('Yazılan məbləğ borcdan çoxdur.')->assertSee('60,00 AZN avans verilir')->assertSee('düyməsini basın. Sənədin fotosunu yenidən seçin.');
        // Nobody has paid yet: the debt to a master comes from his terms, so there is nothing to write.
        $this->writes(['whom' => $deal->performer_id])->assertRedirect($form);
        $this->get($form)->assertSee('Elşən bu layihədə razılaşma ilə işləyir: ona borc razılaşması üzrə hesablanır, xərc yazmaq lazım deyil. Pul verilibsə, hesabı seçin və “Ödənişi yaz” düyməsini basın.');
        $this->assertSame(0, Expense::count());
    }

    /** "Back" in the browser leads to the expense again. Pressed once more, it does not pay a second time. */
    public function test_back_and_a_second_press_pay_nobody_twice(): void
    {
        $deal = $this->deal('Elşən', 'fixed', '440');
        $this->accrue($deal, who: 'director');
        $sent = ['whom' => $deal->performer_id, 'amount' => '200', 'account_id' => $this->cash->id, 'form_key' => $this->key()];
        foreach ([1, 2] as $time) {
            $to = $this->writes($sent)->headers->get('Location');
            $answer = $this->post($to, self::fields($this->get($to)))->assertSessionHasNoErrors();
        }
        $answer->assertSessionHas('warning');
        $this->assertSame([1, '240.00'], [MoneyOperation::where('kind', 'performer_payment')->count(), $this->owed($deal)[2]]);
        // Somebody else was meant after all. The money has left the cash box once, so it is taken back first.
        $payment = MoneyOperation::where('kind', 'performer_payment')->sole();
        $this->writes($other = [...$sent, 'whom' => 'none', 'payee' => 'Fəhlə'])->assertSessionHasErrors(['project' => "Bu pul artıq ödəniş kimi yazılıb: Ödəniş № {$payment->id}, Elşən. Səhvdirsə, əvvəlcə onu geri alın."]);
        $this->assertSame([0, '9800.00'], [Expense::count(), $this->balance($this->cash)]);
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->writes($other)->assertSessionHasNoErrors();
        $this->writes($other)->assertSessionHas('warning');
        $this->assertSame([1, 'Fəhlə', '9800.00'], [Expense::count(), Expense::sole()->payee, $this->balance($this->cash)]);
    }

    /** The other way round: the money stands there as an expense, and then he sees that it was for a master. */
    public function test_what_is_an_expense_already_does_not_become_a_payment_as_well(): void
    {
        $deal = $this->deal('Elşən', 'fixed', '440');
        $this->accrue($deal, who: 'director');
        // He has the form of the payment open in another window.
        $sent = ['amount' => '300', 'account_id' => $this->cash->id, 'form_key' => $this->key()];
        $to = $this->writes([...$sent, 'whom' => $deal->performer_id])->headers->get('Location');
        $form = self::fields($this->get($to));
        $this->writes([...$sent, 'whom' => 'none', 'payee' => 'Elşən'])->assertSessionHas('success', 'Xərc yazıldı.');
        $said = ['project' => 'Bu pul artıq xərc kimi yazılıb: '.($expense = Expense::sole())->title().'. Səhvdirsə, əvvəlcə onu ləğv edin.'];
        $this->writes([...$sent, 'whom' => $deal->performer_id])->assertRedirect($this->page())->assertSessionHasErrors($said);
        $this->post($to, $form)->assertSessionHasErrors($said);
        $this->assertSame(['9700.00', '440.00'], [$this->balance($this->cash), $this->owed($deal)[2]]);
        $this->reverse(MoneyOperation::sole())->assertSessionHasNoErrors();
        $this->post(route('expenses.cancel', $expense->id), ['reason' => 'Ustanın puludur'])->assertSessionHasNoErrors();
        $this->post($to, $form)->assertSessionHasNoErrors();
        $this->assertSame(['9700.00', '140.00'], [$this->balance($this->cash), $this->owed($deal)[2]]);
    }

    public function test_a_job_done_once_stays_an_expense(): void
    {
        $deal = $this->deal('Elşən', 'fixed', '440');
        $this->writes(['whom' => 'none', 'payee' => 'Fəhlə Tural', 'amount' => '60', 'account_id' => $this->cash->id])->assertSessionHasNoErrors()->assertSessionHas('success', 'Xərc yazıldı.');
        $expense = Expense::sole();
        $this->assertSame([self::WAGES, 'Fəhlə Tural', '60.00', ['0.00', '0.00', '0.00', '0.00']], [$expense->category_id, $expense->payee, $expense->amount, $this->owed($deal)]);
        $this->get(route('expenses.show', $expense->id))->assertOk()->assertSee('Fəhlə Tural')->assertSee('60,00');
    }

    public function test_nobody_is_asked_where_there_is_nothing_to_ask(): void
    {
        // Nobody has terms here, and what is written in another project does not matter.
        $this->deal('Vaqif', 'day', '35', project: $this->bridge());
        $this->switchTo('finance')->get($this->page())->assertDontSee('Layihədə işləyən ustaya');
        $this->writes()->assertSessionHasNoErrors();
        $deal = $this->deal('Elşən', 'day', '35');
        // Transport is no wage. An answer that nobody has asked for changes nothing.
        $this->writes(['category_id' => self::TRANSPORT])->assertSessionHasNoErrors();
        $this->writes(['category_id' => self::TRANSPORT, 'whom' => $deal->performer_id])->assertSessionHasNoErrors();
        $this->assertSame([3, 0], [Expense::count(), MoneyOperation::count()]);
        // After the question he corrects what the money is for, and does not have to answer any more.
        $this->writes()->assertSessionHasErrors('whom');
        $this->writes(['category_id' => self::TRANSPORT, 'whom' => ''])->assertSessionHasNoErrors();
        foreach (ExpenseCategory::orderBy('id')->get() as $category) {
            $answer = $this->writes(['category_id' => $category->id]);
            in_array($category->name, ['İş haqqı', 'İcarə', 'Texnika', 'Subpodrat'], true) ? $answer->assertSessionHasErrors('whom') : $answer->assertSessionHasNoErrors();
        }
    }

    /** The example of the task: 800 were paid as an expense for the first 100 m² of 500. */
    public function test_old_expenses_are_paid_as_before(): void
    {
        $plaster = $this->line('1', '500', more: ['name' => 'Suvaq', 'kind' => 'work', 'purchase_price' => null]);
        $old = $this->spend('800', ['payee' => 'Elşən']);
        $pay = fn (string $amount) => $this->switchTo('finance')->post(route('expenses.pay', $old->id), ['account_id' => $this->cash->id, 'amount' => $amount, 'happened_on' => '2026-12-28', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $pay('500');
        $deal = $this->deal('Elşən', 'volume', '8', $plaster, ['quantity' => '500', 'settled_quantity' => '100']);
        $this->accepted($plaster, '180');
        $this->assertSame('80', qty($this->wages()->jobs[$deal->job_id]->free));
        $this->accrue($deal, '80');
        // The rest of the old expense is paid where it stands, and nobody asks whose it is.
        $this->switchTo('finance')->get(route('expenses.show', $old->id))->assertSee('300,00');
        $pay('300');
        $wages = $this->wages();
        $cost = $wages->of($this->project->id)->accrued->plus(Expense::sum('amount'));
        $this->assertSame(['1440.00', ['640.00', '0.00', '640.00', '0.00'], '3200.00'], [(string) $cost, $this->owed($deal), (string) Deals::agreed($wages->deals[$deal->id])]);

        // What he gets now is written on his account, and the cost stays what it was.
        $to = $this->writes(['whom' => $deal->performer_id, 'amount' => '640', 'account_id' => $this->cash->id])->headers->get('Location');
        $this->post($to, self::fields($this->get($to)))->assertSessionHasNoErrors();
        $this->assertSame([['640.00', '640.00', '0.00', '0.00'], 1, '800.00'], [$this->owed($deal), Expense::count(), $old->refresh()->amount]);
    }

    /** His own categories, and the old ones as well. */
    public function test_the_director_says_what_a_category_is_about(): void
    {
        $this->deal('Elşən', 'day', '35');
        $this->switchTo('finance')->get(route('expenses'))->assertOk()->assertDontSee('Nəyə aiddir?');
        $this->put(route('expenses.covers'), ['rows' => [self::WAGES => '']])->assertForbidden();

        $add = fn (string $name, string $covers) => $this->switchTo('director')->from(route('expenses'))->post(route('expenses.category'), ['name' => $name, 'covers' => $covers]);
        $this->get(route('expenses'));
        $add('Sığorta', '')->assertSessionHasNoErrors();
        $this->assertSaidIn('kateqoriya', '«Fəhlə» kateqoriyası əlavə edildi.', $add('Fəhlə', 'labour')->assertSessionHasNoErrors());
        $add('Qaz', 'gas')->assertSessionHasErrors(['covers' => 'Siyahıdan seçin.']);
        [$insurance, $worker] = [ExpenseCategory::firstWhere('name', 'Sığorta'), ExpenseCategory::firstWhere('name', 'Fəhlə')];
        $this->assertSame([null, 'labour'], [$insurance->covers, $worker->covers]);
        $this->writes(['category_id' => $insurance->id])->assertSessionHasNoErrors();
        $this->writes(['category_id' => $worker->id])->assertSessionHasErrors('whom');

        // Tools are given to a master here, and what is called rent is a flat for the workers.
        $page = $this->switchTo('director')->get(route('expenses'))->assertSee('Kateqoriyalar nəyə aiddir?');
        $rows = fn (TestResponse $page): array => preg_match_all('/name="rows\[(\d+)\]".*?<\/select>/s', $page->getContent(), $found, PREG_SET_ORDER) ? array_map(fn (string $list) => preg_match('/<option value="(\w+)"\s+selected/', $list, $value) ? $value[1] : '', array_column($found, 0, 1)) : [];
        $this->assertSame([1 => 'labour', 2 => 'transport', 3 => 'machine', 4 => 'machine', 5 => '', 6 => '', 7 => '', 8 => 'labour', 9 => '', 10 => 'fuel', 11 => 'operator', $insurance->id => '', $worker->id => 'labour'], $rows($page));
        $fresh = fn () => $this->switchTo('director')->versionOf(route('expenses'));
        $version = $fresh();
        $changed = [self::TOOLS => 'labour', 3 => ''] + $rows($page);
        $send = fn (array $rows, string $version) => $this->switchTo('director')->from(route('expenses'))->put(route('expenses.covers'), ['rows' => $rows, 'version' => $version]);
        $this->assertSaidIn('kateqoriya', 'Yadda saxlanıldı.', $send($changed, $version)->assertSessionHasNoErrors());
        // The second press changes nothing more, and is no quarrel with anybody.
        $send($changed, $version)->assertSessionHasNoErrors();
        $this->assertSame(['Xərc kateqoriyaları nəyə aiddir: İcarə → adi xərc, Alət → usta, briqada və ya podratçı'], LogEntry::where('text', 'like', '%nəyə aiddir%')->pluck('text')->all());
        $this->writes(['category_id' => self::TOOLS])->assertSessionHasErrors('whom');
        $this->writes(['category_id' => 3])->assertSessionHasNoErrors();
        $send([self::TOOLS => 'gas'], $fresh())->assertSessionHasErrors(['rows.'.self::TOOLS => 'Siyahıdan seçin.']);
        // What no category has for its number is nobody's.
        $send([999999999 => 'labour', self::WAGES.',5' => '', '00'.self::WAGES => '', 'x' => 'labour'], $fresh())->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([13, 'labour'], [ExpenseCategory::count(), ExpenseCategory::find(self::WAGES)->covers]);
    }

    /** Another director has changed them meanwhile. What was chosen stays, and what he has changed is not overwritten unseen. */
    public function test_an_old_page_of_the_categories(): void
    {
        $page = route('expenses');
        $version = $this->switchTo('director')->versionOf($page);
        ExpenseCategory::find(self::TOOLS)->update(['covers' => 'labour']);
        $mine = ['rows' => [self::TRANSPORT => 'labour', self::TOOLS => ''], 'version' => $version];
        $this->from($page)->put(route('expenses.covers'), $mine)->assertSessionHasErrors('project');
        $this->from($page)->put(route('expenses.covers'), $mine);
        $again = $this->get($page)->assertOk()->assertSee('Siz yazarkən başqa əməkdaş kateqoriyaları dəyişib.');
        $this->assertMatchesRegularExpression('/<details class="more"\s+open\s*><summary class="btn quiet">Kateqoriyalar nəyə aiddir\?/', $again->getContent());
        preg_match('/<select id="rows-2".*?<\/select>/s', $again->getContent(), $list);
        $this->assertMatchesRegularExpression('/value="labour"\s+selected/', $list[0]);
        $this->assertSame(['transport', 'labour'], [ExpenseCategory::find(self::TRANSPORT)->covers, ExpenseCategory::find(self::TOOLS)->covers]);
        $this->put(route('expenses.covers'), [...$mine, 'version' => $this->versionOf($page)])->assertSessionHasNoErrors();
        $this->assertSame(['labour', null], [ExpenseCategory::find(self::TRANSPORT)->covers, ExpenseCategory::find(self::TOOLS)->covers]);
    }

    /** No page sends a master to the expenses any more. */
    public function test_where_the_pages_send_those_who_pay_a_master(): void
    {
        $this->deal('Elşən', 'day', '35');
        $this->switchTo('finance');
        foreach ([route('expenses'), $this->page(), route('projects.show', $this->project->id), route('payments.create'), route('payments')] as $page) {
            $said = $this->said($this->get($page)->assertOk());
            foreach (['iş haqqı, nəqliyyat', 'İş haqqı, nəqliyyat', 'Usta, briqada və ya şirkət'] as $old) {
                $this->assertStringNotContainsString($old, $said, $page);
            }
        }
        $this->get(route('expenses'))->assertSee('Layihədə işləyən ustaya və ya texnikanın sahibinə verilən pul')->assertSee(route('payments.create'));
        // Whoever only reads the expenses is not sent to a page that he may not open.
        $this->switchTo('buyer')->get(route('expenses'))->assertOk()->assertDontSee(route('payments.create'))->assertDontSee('Elşən');
    }
}
