<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\Notice;
use App\Models\Project;
use App\Models\ReceiptLine;
use App\Models\StockMovement;
use App\Support\Control\Duties;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** The bell: who is told about what, and when it falls silent. */
class NoticesTest extends TestCase
{
    use BuildsProject, ChecksChanges, MakesWorkbook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** @return array<string, list<string>> unread types by person */
    private function unread(): array
    {
        $names = array_flip(array_map(fn ($user) => $user->id, $this->people));

        return Notice::whereNull('read_at')->orderBy('type')->get()->groupBy(fn (Notice $notice) => $names[$notice->notifiable_id])->map(fn ($notices) => $notices->pluck('type')->all())->sortKeys()->all();
    }

    private function bell(string $who): string
    {
        preg_match('/<a class="bell".*?<\/a>/s', $this->switchTo($who)->get(route('home'))->assertOk()->getContent(), $found);

        return trim(strip_tags($found[0] ?? 'no bell'));
    }

    public function test_a_request_calls_the_buyer_until_all_of_it_is_decided(): void
    {
        $line = $this->ask($this->line('1', '100'), '10', send: false);
        $this->assertSame([], $this->unread());
        $this->post(route('requests.send', $line->request_id));
        $this->assertSame(['buyer' => ['request']], $this->unread());
        $this->assertSame('1', $this->bell('buyer'));
        $this->get(route('notices'))->assertOk()->assertSeeInOrder(['Material sifarişi', $line->request->title().', Foreman', 'Məktəb', '23.12.2026 10:00', 'Yeni']);
        $this->decide($line, '0')->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread());
        $this->assertSame('', $this->bell('buyer'));
        // Taken back, the decision is waited for again, but the buyer who did it knows.
        $this->post(route('purchases.decide', $line->id), ['undo' => 1]);
        $this->assertSame([], $this->unread());
    }

    public function test_a_cancelled_request_calls_nobody(): void
    {
        $line = $this->ask($this->line('1', '100'), '10');
        $this->post(route('requests.cancel', $line->request_id), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread());
    }

    public function test_a_report_goes_to_the_manager_and_back(): void
    {
        $line = $this->line('1', '100');
        $report = $this->reported([[$line, '5']]);
        $this->assertSame(['manager' => ['report']], $this->unread());
        $this->switchTo('manager')->post(route('reports.back', $report->id), ['reason' => 'Foto yoxdur']);
        $this->assertSame(['foreman' => ['returned']], $this->unread());
        $this->switchTo('foreman')->get(route('notices'))->assertSeeInOrder(['Hesabat geri qaytarılıb', 'Səbəb: Foto yoxdur']);
        $this->post(route('reports.send', $report->id));
        // The same report again: the old notification has become new, and there is still only one.
        $this->assertSame(['manager' => ['report']], $this->unread());
        $this->assertSame(1, Notice::where('type', 'report')->count());
        $this->approve($report)->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread());
    }

    public function test_a_manager_does_not_approve_own_report_so_the_director_is_called(): void
    {
        $this->reported([[$this->line('1', '100'), '5']], who: 'manager');
        $this->assertSame(['director' => ['report']], $this->unread());
    }

    public function test_where_the_team_has_nobody_for_it_the_director_is_called(): void
    {
        $this->people['buyer']->forceFill(['is_active' => false])->save();
        $this->ask($this->line('1', '100'), '10');
        $this->assertSame(['director' => ['request']], $this->unread());
    }

    public function test_a_material_outside_the_estimate_calls_the_estimator_until_it_is_checked(): void
    {
        $extra = ['name' => 'Bolt', 'unit' => 'ədəd', 'site_id' => $this->line('1', '100')->site_id, 'extra_reason' => 'x', 'esas' => 'yox', 'quantity' => '5', 'needed_on' => '2026-12-26', 'form_key' => $this->key()];
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $extra)->assertSessionHasNoErrors();
        $this->assertSame([], $this->unread());
        $this->post(route('requests.send', MaterialRequest::sole()->id))->assertSessionHasNoErrors();
        $this->assertSame(['buyer' => ['request'], 'estimator' => ['extra']], $this->unread());
        $this->switchTo('estimator')->get(route('notices'))->assertSeeInOrder(['Material yoxlama gözləyir', 'Bolt']);
        $this->post(route('extras.approve', ExtraMaterial::sole()->id))->assertSessionHasNoErrors();
        $this->assertSame(['buyer' => ['request']], $this->unread());
    }

    public function test_one_notification_names_every_material_that_waits(): void
    {
        $site = $this->line('1', '100')->site_id;
        foreach (['Bolt', 'Qayka'] as $name) {
            $form = ['name' => $name, 'unit' => 'ədəd', 'site_id' => $site, 'extra_reason' => 'x', 'esas' => 'yox', 'quantity' => '5', 'needed_on' => '2026-12-26', 'form_key' => $this->key()];
            $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $form)->assertSessionHasNoErrors();
            $this->post(route('requests.send', MaterialRequest::latest('id')->first()->id))->assertSessionHasNoErrors();
        }
        $this->switchTo('estimator')->get(route('notices'))->assertSee('Qayka, Bolt');
        $approve = fn (string $name) => $this->post(route('extras.approve', ExtraMaterial::where('name', $name)->sole()->id))->assertSessionHasNoErrors();
        $approve('Qayka');
        $this->assertSame(['Bolt', '1'], [Notice::where('type', 'extra')->sole()->data['text'], $this->bell('estimator')]);
        $approve('Bolt');
        $this->assertSame('', $this->bell('estimator'));
    }

    public function test_a_material_that_is_gone_does_not_wait_any_more(): void
    {
        $receipt = $this->startReceipt(null);
        $this->post(route('receipts.line', $receipt->id), ['esas' => 'yox', 'site_id' => $this->line('1', '100')->site_id, 'name' => 'Bolt', 'unit' => 'ədəd', 'extra_reason' => 'x', 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->postReceipt($receipt, ['5'])->assertSessionHasNoErrors();
        $this->assertSame(['estimator' => ['extra']], $this->unread());
        // Turned back on the page of the material, and not together with the whole receipt.
        $this->post(route('stock.reverse', StockMovement::sole()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame([0, []], [ExtraMaterial::waiting()->count(), $this->unread()]);
    }

    public function test_a_payment_is_reminded_of_three_days_ahead_and_when_it_is_late(): void
    {
        $invoice = $this->invoice([[$this->line('1', '100'), '10', '10']], ['due_on' => '2026-12-27']);
        $this->assertSame([], $this->unread());
        // Nobody has to press anything: the first page of the day does it.
        $this->travelTo('2026-12-24 08:00');
        $this->assertSame('1', $this->bell('finance'));
        $this->get(route('notices'))->assertSeeInOrder(['Ödəniş vaxtı yaxınlaşır', "İnvoys № {$invoice->number}, Metal MMC. Son tarix: 27.12.2026"]);
        $this->travelTo('2026-12-27 20:00');
        $this->bell('finance');
        $this->assertSame(['finance' => ['due']], $this->unread());
        $this->travelTo('2026-12-28 08:00');
        $this->bell('finance');
        $this->assertSame(['finance' => ['late']], $this->unread());
        $this->get(route('notices'))->assertSee('Ödəniş vaxtı keçib')->assertDontSee('Ödəniş vaxtı yaxınlaşır');
        // Read is read: the same thing is not repeated every morning.
        $this->post(route('notices.read'));
        $this->travelTo('2026-12-29 08:00');
        $this->assertSame('', $this->bell('finance'));

        $payment = $this->paid($this->account(), '100');
        $this->assertSame(0, Notice::count());
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->assertSame(['finance' => ['late']], $this->unread());
        // As long as something is left to pay, it stays.
        $part = $this->paid(Account::sole(), '40');
        $this->assertSame(['finance' => ['late']], $this->unread());
        $this->reverse($part)->assertSessionHasNoErrors();
        $this->post(route('invoices.cancel', $invoice->id), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 0], [$invoice->fresh()->status, Notice::count()]);
    }

    public function test_what_has_to_be_paid_names_the_supplier_as_it_is_called_now(): void
    {
        $this->invoice([[$this->line('1', '100'), '10', '10']], ['due_on' => '2026-12-25']);
        $this->post(route('notices.read'));
        $this->switchTo('buyer')->put(route('suppliers.update', $this->supplier->id), ['name' => 'Metal və oğulları', 'version' => $this->versionOf(route('suppliers.edit', $this->supplier->id))])->assertSessionHasNoErrors();
        $this->assertStringContainsString(', Metal və oğulları. ', Notice::sole()->data['text']);
        // Nobody is told once more because of a name.
        $this->assertSame([], $this->unread());
    }

    /** Another person pays from now on. */
    public function test_a_new_accountant_learns_at_once_what_has_to_be_paid(): void
    {
        $this->invoice([[$this->line('1', '100'), '10', '10']], ['due_on' => '2026-12-25']);
        $this->assertSame(['finance' => ['due']], $this->unread());
        $this->people['sona'] = $this->person('sona', [Role::Finance]);
        $save = fn (string $name, array $projects, array $had) => $this->switchTo('admin')->put(route('users.update', $this->people[$name]->id), [
            'full_name' => $name, 'username' => $name, 'roles' => ['finance'], 'projects' => $projects, 'had' => implode(',', $had), 'is_active' => '1',
        ])->assertSessionHasNoErrors();
        $save('sona', [$this->project->id], []);
        $this->assertSame(['finance' => ['due'], 'sona' => ['due']], $this->unread());
        $save('finance', [], [$this->project->id]);
        $this->assertSame(['sona' => ['due']], $this->unread());
    }

    public function test_an_invoice_that_is_already_late_when_it_is_entered(): void
    {
        $this->invoice([[$this->line('1', '100'), '10', '10']], ['dated_on' => '2026-12-01', 'due_on' => '2026-12-20'], post: false);
        $this->assertSame(0, Notice::count());
        $this->postInvoice(Invoice::sole())->assertSessionHasNoErrors();
        $this->assertSame(['finance' => ['late']], $this->unread());
        // The page itself is the answer, however the person got there.
        $this->get(route('invoices.show', Invoice::sole()->id))->assertOk();
        $this->assertSame([], $this->unread());
    }

    public function test_an_invoice_of_two_projects_is_one_notification(): void
    {
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['finance']);
        $this->invoice([[$this->line('1', '100'), '10', '10'], [$this->line('1', '50', project: $other), '5', '10']], ['due_on' => '2026-12-24']);
        $this->assertSame(['finance' => ['due']], $this->unread());
    }

    public function test_a_reminder_leads_to_the_project_where_something_is_still_owed(): void
    {
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['finance']);
        $invoice = $this->invoice([[$this->line('1', '100'), '10', '10'], [$this->line('1', '50', project: $other), '5', '10']], ['due_on' => '2026-12-24']);
        $this->assertSame($this->project->id, Notice::sole()->project_id);
        $payment = $this->paid($this->account(), '100', ["{$invoice->id}-{$this->project->id}" => '100']);
        $this->assertSame(['0.00', '50.00', $other->id], [(string) $this->debt()->debt(), (string) $this->debt($other)->debt(), Notice::sole()->project_id]);
        $this->assertSame(['finance' => ['due']], $this->unread());

        // Owed in both again, but the person pays only for the second one from now on.
        $this->reverse($payment)->assertSessionHasNoErrors();
        $this->assertSame($this->project->id, Notice::sole()->project_id);
        $this->project->members()->detach($this->people['finance']);
        $this->travelTo('2026-12-24 08:00');
        $this->assertSame('1', $this->bell('finance'));
        $this->get(route('notices'))->assertSee('Bağça')->assertDontSee('Məktəb');
    }

    public function test_goods_that_go_back_to_the_supplier_end_the_reminder(): void
    {
        $line = $this->line('1', '100');
        $this->bring($line, '10', '10');
        $this->invoice([[$line, '10', '10']], ['dated_on' => '2026-12-01', 'due_on' => '2026-12-20']);
        $back = fn (string $quantity) => $this->move($line, 'techizatciya', $quantity, ['receipt_line_id' => ReceiptLine::sole()->id, 'reason' => 'Yararsızdır'])->assertSessionHasNoErrors();
        $back('4');
        $this->assertSame(['60.00', ['finance' => ['late']]], [(string) $this->debt()->debt(), $this->unread()]);
        $back('6');
        $this->assertSame(['0.00', []], [(string) $this->debt()->debt(), $this->unread()]);
        // The second return was a mistake: the goods are here, and they have to be paid for.
        $this->post(route('stock.reverse', StockMovement::where('kind', 'supplier_return')->latest('id')->first()->id), ['reason' => 'Səhv'])->assertSessionHasNoErrors();
        $this->assertSame(['60.00', ['finance' => ['late']]], [(string) $this->debt()->debt(), $this->unread()]);
    }

    public function test_a_reminder_that_could_not_be_written_is_tried_again(): void
    {
        $this->invoice([[$this->line('1', '100'), '10', '10']], ['due_on' => '2026-12-27']);
        $this->travelTo('2026-12-24 08:00');
        $broken = true;
        DB::listen(function (QueryExecuted $query) use (&$broken): void {
            if ($broken && preg_match('/^insert.*notifications/', $query->sql)) {
                throw new RuntimeException('Out of order');
            }
        });
        Exceptions::fake();
        $this->switchTo('finance')->get(route('home'))->assertOk();
        Exceptions::assertReported(RuntimeException::class);
        $this->assertSame([], $this->unread());
        $broken = false;
        $this->get(route('home'))->assertOk();
        $this->assertSame(['finance' => ['due']], $this->unread());
    }

    public function test_whatever_the_role_is_now_no_notification_leads_to_a_refusal(): void
    {
        $line = $this->line('1', '100');
        [$request, $report, $task] = [$this->ask($line, '10')->request_id, $this->reported([[$line, '5']])->id, $this->task()->id];
        $invoice = $this->invoice([[$line, '10', '10']])->id;
        $tender = $this->tender();
        $offer = $this->offer($tender)->id;
        $this->contract($tender);
        $change = $this->changeAsked(who: 'manager', project: $tender);
        $sheet = $change->answers()->forceCreate(['what' => $change->what, 'lines' => [], 'amount' => '0', 'vat' => 'ƏDV-siz', 'days' => 3, 'sent_by' => $this->people['director']->id, 'sent_at' => now(), 'answer_by' => today()->addDays(7), 'form_key' => $this->key()])->id;
        $change->forceFill(['status' => 'asked'])->save();
        $this->volume($this->drawing(), $line, '120');
        [$order, $works, $materials] = [$this->ordered($line, '10', more: ['excess_reason' => 'Ehtiyat'])->id, "schedule:{$this->project->id}", "materials:{$this->project->id}"];
        [$approval, $draft, $receipt] = [$this->sendToCustomer($this->askCustomer($line))->id, $this->askCustomer($this->line('2', '100'))->id, $this->bring($line, '1', '10')->id];
        $transfer = $this->give($line, $this->line('1', '100', 'B02'), '1', who: 'storekeeper')->id;
        // There is a second building now, so it matters which of them general material is for.
        $this->bring($cement = $this->line('8', '50', 'UM', ['kind' => 'material', 'name' => 'Sement']), '1', '10');
        $accrual = $this->accrue($this->deal('Elşən', 'fixed', '900'))->id;
        // One of every kind for one person, who gets a new role again and again.
        $subjects = ['request' => "request:{$request}", 'order_check' => "order:{$order}", 'report' => "report:{$report}", 'returned' => "report:{$report}", 'report_due' => "reports:{$this->people['estimator']->id}", 'due' => "invoice:{$invoice}", 'late' => "invoice:{$invoice}", 'extra' => "extras:{$this->project->id}", 'task' => "task:{$task}",
            'tender' => "tender:{$tender->id}", 'offer' => "offer:{$offer}", 'offer_back' => "offer:{$offer}", 'offer_ok' => "offer:{$offer}", 'contract' => "contract:{$tender->id}", 'difference' => "difference:{$this->project->id}/s{$line->id}", 'preparation' => "preparations:{$this->project->id}/{$this->people['estimator']->id}",
            'work_start' => $works, 'work_late' => $works, 'work_material' => $materials, 'purchase' => $materials, 'delivery' => "order:{$order}", 'surplus' => "order:{$order}",
            'approval_ask' => "decision:{$this->project->id}/{$approval}", 'approval_due' => "approval:{$approval}", 'approval_check' => "approval:{$draft}", 'approval_back' => "approval:{$draft}", 'approval_answer' => "approval:{$approval}", 'approval_rule' => "approval_rules:{$this->project->id}", 'misfit' => "receipt:{$receipt}", 'handout' => "handouts:{$this->project->id}",
            'transfer_ask' => "transfer:{$transfer}", 'transfer_answer' => "transfer:{$transfer}",
            'reserve' => "reserve:{$this->project->id}/{$cement->id}",
            'change' => "change:{$change->id}", 'change_ask' => "agreement:{$tender->id}/{$sheet}", 'change_due' => "change:{$change->id}", 'change_result' => "change:{$change->id}", 'change_work' => "{$works}/{$change->id}", 'change_stock' => "stock:{$this->project->id}/{$line->ref()}/{$change->id}",
            ...array_fill_keys(['terms', 'wage_price', 'accrual'], $masters = "workers:{$this->project->id}"), 'salary' => "salaries:{$this->project->id}", ...array_fill_keys(['package', 'montage', 'wage_over'], $masters),
            'accrual_back' => "accrual:{$accrual}", 'montage_off' => "{$masters}/{$invoice}", 'wages' => "wages:{$this->project->id}", 'cost' => "cost:{$this->project->id}"];
        $this->assertSame(array_keys(Notice::TYPES), array_keys($subjects));
        Notice::query()->delete();
        $person = $this->people['estimator'];
        foreach ($subjects as $type => $subject) {
            Notices::tell($type, $subject, str_starts_with($type, 'change') ? $tender : $this->project, [$person], "Söz: {$type}.", match ($type) {
                'surplus' => ['lines' => [$line->id => '10']], 'report_due' => ['day' => ['2026-12-22'], 'isOnly' => true], default => []
            });
        }
        $this->assertSame(50, Notice::where('notifiable_id', $person->id)->count());
        [$offers, $early, $plan] = [['tender', 'offer', 'offer_back', 'offer_ok', 'contract', 'difference'], ['request', 'report', 'returned', 'extra', 'task', 'preparation'], ['work_start', 'work_late', 'work_material', 'purchase', 'change_work']];
        // The questions themselves go to the customer alone.
        [$staff, $answers, $changes] = [array_values(array_diff(array_keys($subjects), ['approval_ask', 'change_ask'])), ['approval_due', 'approval_answer', 'misfit', 'handout', 'transfer_answer', 'change_stock'], ['change', 'change_due', 'change_result']];
        // Only whoever pays can pay the salaries.
        $labour = ['terms', 'wage_price', 'accrual', 'salary', 'package', 'montage', 'wage_over', 'accrual_back', 'montage_off'];
        foreach ([
            // That a project costs more than was planned is for the director alone.
            [Role::Director, $staff], [Role::Manager, array_values(array_diff($staff, ['wages', 'cost']))],
            [Role::Estimator, ['reserve', ...$early, ...$offers, ...$plan, ...$answers, ...$changes, ...$labour]], [Role::Foreman, ['report_due', ...$early, ...$plan, ...$answers, ...$changes, ...$labour]],
            [Role::Buyer, ['request', 'order_check', 'due', 'late', 'extra', 'task', 'preparation', 'delivery', 'surplus', 'approval_check', 'approval_back', ...$plan, ...$answers]], [Role::Storekeeper, ['request', 'order_check', 'extra', 'task', 'preparation', 'delivery', 'surplus', 'reserve', ...$plan, ...$answers]], [Role::Finance, ['order_check', 'due', 'late', 'extra', 'task', 'contract', 'preparation', 'delivery', 'surplus', 'misfit', 'handout', 'transfer_answer', 'change_stock', ...$plan, ...$changes, ...$labour, 'wages']],
            [Role::Customer, ['approval_ask', 'change_ask']],
        ] as [$role, $types]) {
            $person->setRoles([$role->value]);
            Notice::where('notifiable_id', $person->id)->update(['read_at' => null]);
            $this->assertSame(count($types), Notices::unread($person), $role->value);
            // The reminders are left as they are today.
            $page = $this->switchTo($person)->withSession(array_fill_keys(['reminded_on', 'tenders_on', 'warned_on', 'reports_on', 'costs_on'], today()->format('Y-m-d')))->get(route('notices'))->assertOk();
            foreach (Notice::where('notifiable_id', $person->id)->get() as $notice) {
                $listed = in_array($notice->type, $types, true);
                $listed ? $page->assertSee("Söz: {$notice->type}.") : $page->assertDontSee("Söz: {$notice->type}.");
                $this->followingRedirects()->get(route('notices.open', $notice->id))->assertStatus($listed ? 200 : 404);
            }
        }
    }

    /** @return array<string, array{string, bool}> what is said about a report that is missing, and whether it is still new, by person */
    private function missing(): array
    {
        $names = array_flip(array_map(fn ($user) => $user->id, $this->people));

        return Notice::where('type', 'report_due')->orderBy('notifiable_id')->get()->mapWithKeys(fn (Notice $notice) => [$names[$notice->notifiable_id] => [$notice->data['text'], $notice->read_at === null]])->all();
    }

    private static function owes(string $day, string $until = 'Bu gün günün', bool $isChosen = true): string
    {
        return "{$day} üçün gündəlik hesabat yazılmayıb. ".($isChosen ? '' : 'Layihəni açıb “Hesabat yaz” düyməsini basın və bu tarixi seçin. ')."{$until} sonuna qədər yazsanız, vaxtında sayılacaq.";
    }

    /** The director reads on the page of control who has not written. Whoever has to write hears of it while the report still comes in time. */
    public function test_a_foreman_without_a_report_is_told_with_the_first_page_of_the_next_day(): void
    {
        Duties::sync();
        // This day is not over yet.
        $this->assertSame('', $this->bell('foreman'));
        $this->travelTo('2026-12-24 08:00');
        foreach (array_diff(array_keys($this->people), ['foreman']) as $who) {
            $this->switchTo($who)->get(route('home'));
            $this->assertArrayNotHasKey('reports_on', Notices::daily($this->people[$who]), $who);
        }
        $this->assertSame([], $this->missing());

        $this->assertSame('1', $this->bell('foreman'));
        $this->assertSame(['foreman' => [self::owes('23.12.2026'), true]], $this->missing());
        $this->assertStringContainsString('Gündəlik hesabat göndərilməyib '.self::owes('23.12.2026').' L-001 Məktəb, 24.12.2026 08:00 Yeni', $this->said($this->get(route('notices'))->assertOk()));
        // The form is open on the day that is missing, and otherwise on this one.
        $form = route('reports.create', [$this->project->id, 'gun' => '2026-12-23']);
        $this->get(route('notices.open', Notice::sole()->id))->assertRedirect($form);
        $day = fn (string $url) => preg_match('/name="work_date"[^>]* value="([^"]*)"/', $this->get($url)->assertOk()->getContent(), $found) ? $found[1] : null;
        $this->assertSame(['2026-12-23', '2026-12-24', '2026-12-24', '2026-12-24'], array_map($day, [$form, route('reports.create', $this->project->id), "{$form}1", route('reports.create', [$this->project->id, 'gun' => '2026-12-22'])]));
        $this->assertSame(['foreman' => [self::owes('23.12.2026'), false]], $this->missing());

        // The report of this day is not the one that is missing, and a draft has not been handed in.
        $line = $this->line('1', '100');
        $this->reported([[$line, '5']]);
        $this->fill($draft = $this->report(more: ['work_date' => '2026-12-23']), [[$line, '5']]);
        $this->assertSame('', $this->bell('foreman'), 'What has been read is not new again on the same day.');
        $this->assertCount(1, $this->missing());
        $this->post(route('reports.send', $draft->id))->assertSessionHasNoErrors();
        $this->assertSame([], $this->missing());
        // Sent back, it has come all the same.
        $this->switchTo('manager')->post(route('reports.back', $draft->id), ['reason' => 'Foto yoxdur'])->assertSessionHasNoErrors();
        $this->bell('foreman');
        $this->assertSame([], $this->missing());
    }

    /** What is written already is not to be written once more: only the button is missing. */
    public function test_a_report_that_was_written_and_not_sent_is_called_a_draft_and_opened(): void
    {
        $waits = '23.12.2026 üçün gündəlik hesabat qaralamada qalıb, hələ göndərilməyib. Onu tamamlayıb “Hesabatı göndər” düyməsini basın. Bu gün günün sonuna qədər göndərsəniz, vaxtında sayılacaq.';
        $leads = fn (): string => $this->switchTo('foreman')->get(route('notices.open', Notice::where('type', 'report_due')->sole()->id))->headers->get('Location');
        $second = $this->makeProject('Körpü');
        $second->members()->attach($this->people['foreman']);
        Duties::sync();
        $line = $this->line('1', '100');
        $this->fill($draft = $this->report(), [[$line, '5']]);
        // Another day that was never sent says nothing about this one, and somebody else may correct a report of that day.
        $this->report(more: ['work_date' => '2026-12-22']);
        $this->travelTo('2026-12-24 08:00');
        $this->assertSame('1', $this->bell('foreman'));
        $this->assertSame(['foreman' => [$waits, true]], $this->missing());
        $this->assertStringContainsString("Gündəlik hesabat göndərilməyib {$waits} L-001 Məktəb", $this->said($this->get(route('notices'))->assertOk()));
        $this->assertSame(route('reports.show', $draft->id), $leads());
        $this->get($leads())->assertOk()->assertSee('Hesabatı göndər');

        // Moved to this day, it is not about the missing one any more.
        $this->put(route('reports.edit', $draft->id), [...$draft->only(['weather', 'workers']), 'work_date' => '2026-12-24'])->assertSessionHasNoErrors();
        $this->assertSame(['foreman' => [self::owes('23.12.2026', isChosen: false), false]], $this->missing());
        $this->assertSame(route('home'), $leads());
        // Begun today for that day, thrown away, and begun once more in the other project.
        $again = $this->report(more: ['work_date' => '2026-12-23']);
        $this->assertSame([['foreman' => [$waits, false]], route('reports.show', $again->id)], [$this->missing(), $leads()]);
        $this->delete(route('reports.drop', [$this->project->id, $again->id]))->assertSessionHasNoErrors();
        $this->assertSame(['foreman' => [self::owes('23.12.2026', isChosen: false), false]], $this->missing());
        [$first, $this->project] = [$this->project, $second];
        $this->fill($last = $this->report(more: ['work_date' => '2026-12-23']), [[$this->line('1', '100', project: $second), '5']]);
        $this->assertSame([['foreman' => [$waits, false]], route('reports.show', $last->id), $second->id], [$this->missing(), $leads(), Notice::where('type', 'report_due')->sole()->project_id]);
        // In a closed project nobody can send it, so it has to be written in the other one.
        $this->closeProject()->assertSessionHas('success');
        $this->assertSame(['foreman' => [self::owes('23.12.2026'), false]], $this->missing());
        $this->assertSame(route('reports.create', [$first->id, 'gun' => '2026-12-23']), $leads());
        $this->project = $first;
        $this->reported([[$line, '5']], daysAgo: 1);
        $this->assertSame([], $this->missing());
    }

    /** Nobody wants to find a notification for every day of a week that they have missed. */
    public function test_the_next_report_that_is_missing_takes_the_place_of_the_former_one(): void
    {
        Duties::sync();
        $this->travelTo('2026-12-24 08:00');
        $this->bell('foreman');
        $this->post(route('notices.read'));
        // On Friday Thursday is missing, on Saturday nothing, and on Sunday it is Saturday.
        $this->travelTo('2026-12-25 08:00');
        $this->assertSame('1', $this->bell('foreman'));
        $this->assertSame(['foreman' => [self::owes('24.12.2026'), true]], $this->missing());
        $this->reported([[$line = $this->line('1', '100'), '5']]);
        $this->assertSame(['foreman' => [self::owes('24.12.2026'), true]], $this->missing());
        $this->travelTo('2026-12-26 08:00');
        $this->assertSame('', $this->bell('foreman'));
        $this->assertSame([], $this->missing());
        $this->travelTo('2026-12-27 08:00');
        $this->assertSame('1', $this->bell('foreman'));
        $this->assertSame(['foreman' => [self::owes('26.12.2026', '28.12.2026 tarixinin'), true]], $this->missing());
        $this->post(route('notices.read'));
        // On Monday it is still Saturday, and the last chance.
        $this->travelTo('2026-12-28 08:00');
        $this->assertSame('', $this->bell('foreman'));
        $this->assertSame(['foreman' => [self::owes('26.12.2026'), false]], $this->missing());
        $this->reported([[$line, '5']], daysAgo: 2);
        $this->assertSame([], $this->missing());
        // By then it is too late for Saturday, and Monday is what can still be written.
        $this->travelTo('2026-12-29 08:00');
        $this->bell('foreman');
        $this->assertSame(['foreman' => [self::owes('28.12.2026'), true]], $this->missing());
    }

    /** One report a day is enough, whatever the project. */
    public function test_a_foreman_of_several_projects_chooses_where_to_write(): void
    {
        $second = $this->makeProject('Körpü');
        $second->members()->attach($this->people['foreman']);
        Duties::sync();
        $this->travelTo('2026-12-24 08:00');
        $this->assertSame('1', $this->bell('foreman'));
        $this->assertSame(['foreman' => [self::owes('23.12.2026', isChosen: false), true]], $this->missing());
        $this->get(route('notices.open', Notice::sole()->id))->assertRedirect(route('home'));
        // The project where it stood is closed, and there is still another one.
        $this->closeProject()->assertSessionHas('success');
        $this->assertSame(['foreman' => [self::owes('23.12.2026'), false]], $this->missing());
        $this->switchTo('foreman')->get(route('notices.open', Notice::sole()->id))->assertRedirect(route('reports.create', [$second->id, 'gun' => '2026-12-23']));
        $this->project = $second;
        $this->reported([[$this->line('1', '100', project: $second), '5']], daysAgo: 1);
        $this->assertSame([], $this->missing());
    }

    /** Whoever cannot write it any more, or has begun today, is not asked. */
    public function test_nobody_is_asked_for_a_report_that_is_not_theirs_any_more(): void
    {
        $change = function (array $typed): void {
            $foreman = $this->people['foreman'];
            $this->switchTo('admin')->put(route('users.update', $foreman->id), ['full_name' => 'Foreman', 'username' => 'foreman', 'roles' => ['foreman'], 'is_active' => '1', 'had' => (string) $this->project->id, 'projects' => [$this->project->id], ...$typed])->assertSessionHasNoErrors();
        };
        Duties::sync();
        $begin = function (): void {
            $this->travelTo(today()->addWeekdays(1)->setTime(8, 0));
            $this->switchTo($this->people['foreman'] = $this->people['foreman']->fresh())->get(route('home'))->assertOk();
            $this->assertCount(1, $this->missing());
        };
        foreach ([
            'another role' => [['roles' => ['storekeeper']], []], 'out of the team' => [['projects' => []], ['had' => '']], 'switched off' => [['is_active' => '0'], []],
        ] as $what => [$out, $back]) {
            $begin();
            $change($out);
            $this->assertSame([], $this->missing(), $what);
            // It was a slip of the finger: the day before is still owed, and the score counts it.
            $change($back);
            $this->switchTo($this->people['foreman'] = $this->people['foreman']->fresh())->get(route('home'))->assertOk();
            $this->assertCount(1, $this->missing(), $what);
        }
        // Somebody who begins today has nothing to write about yesterday.
        $this->project->members()->attach($this->people['new'] = $this->person('new', [Role::Foreman]));
        Duties::sync();
        $this->switchTo('new')->get(route('home'))->assertOk();
        $this->assertSame(['foreman'], array_keys($this->missing()));
        foreach (['handed' => fn () => $this->saveProject(['status' => 'handed', 'handed_on' => today()->format('Y-m-d')]), 'closed' => fn () => $this->closeProject()] as $status => $stop) {
            $begin();
            $stop()->assertSessionHasNoErrors();
            $this->assertSame([], $this->missing(), $status);
            $status === 'closed' ? $this->reopenProject() : $this->saveProject(['status' => 'active', 'handed_on' => '']);
            Duties::sync();
        }
    }

    /** Closing a project looks again at everybody who has been told, together. */
    public function test_many_foremen_without_a_report_are_looked_at_in_one_go(): void
    {
        $begin = function (int $count): int {
            // Whoever was told in the round before would be told of the new day as well.
            Notice::query()->delete();
            [$first, $second] = [$this->makeProject('Bağça'), $this->makeProject('Körpü')];
            $foremen = array_map(fn (int $i) => $this->person("usta{$count}{$i}", [Role::Foreman]), range(1, $count));
            array_map(fn (Project $project) => $project->members()->attach(array_column($foremen, 'id')), [$first, $second]);
            Duties::sync();
            $this->travelTo(today()->addWeekdays(1)->setTime(8, 0));
            foreach ($foremen as $person) {
                $this->switchTo($person)->get(route('home'))->assertOk();
            }
            $this->project = $first;
            $mark = $this->switchTo('director')->versionOf(route('projects.finish', $first->id));
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->post(route('projects.close', $first->id), ['version' => $mark])->assertSessionHas('success');
            $this->assertSame($count, Notice::where('type', 'report_due')->where('project_id', $second->id)->where('data', 'not like', '%Layihəni açıb%')->count());

            return count(DB::getQueryLog());
        };
        $few = $begin(1);
        $this->assertSame($few, $begin(4));
    }

    /** @return array<string, string> what the buyer has not read about orders that are too much, by order */
    private function surplus(): array
    {
        return Notice::where('type', 'surplus')->where('notifiable_id', $this->people['buyer']->id)->whereNull('read_at')->get()->sortBy('subject', SORT_NATURAL)->mapWithKeys(fn (Notice $notice) => [$notice->subject => str_replace("\u{00A0}", ' ', $notice->data['text'])])->all();
    }

    /** Orders are not cancelled by themselves, so those who can still call them off have to hear of it. */
    public function test_a_smaller_estimate_calls_the_buyer_and_the_manager_about_every_order_that_is_too_much(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        [$roof, $brick, $plaster] = [$this->line('1', '500'), $this->line('2', '1000', more: ['name' => 'Kərpic']), $this->line('3', '100', more: ['name' => 'Suvaq'])];
        $first = $this->ordered($roof, '300');
        $second = $this->buy([[$this->decided($roof, '200'), '200', '10'], [$this->decided($brick, '1000'), '1000', '1']]);
        $this->ordered($plaster, '110', more: ['excess_reason' => 'Tullantı üçün']);
        $this->receive($this->ordered($gone = $this->line('4', '8', more: ['name' => 'Taxta']), '8'), '8');
        Notice::query()->delete();
        $this->renewEstimate([$this->row('1', 'Dam örtüyü', '250'), $this->row('3', 'Suvaq', '100')]);

        // What was ordered last is the easiest to call off. The plaster is no smaller than before, and the wood is here already.
        $this->assertSame(['buyer' => ['surplus', 'surplus'], 'manager' => ['surplus', 'surplus']], $this->unread());
        $this->assertSame([
            "order:{$first->id}" => 'Sifariş № 1, Metal MMC. Dam örtüyü (B01-001): 50 m² artıqdır, indi cəmi 250 m² lazımdır',
            "order:{$second->id}" => 'Sifariş № 2, Metal MMC. Dam örtüyü (B01-001): 200 m² artıqdır, indi cəmi 250 m² lazımdır; Kərpic (B01-002): 1 000 m² artıqdır, bu material daha lazım deyil',
        ], $this->surplus());
        // The page that it leads to says the same.
        $notice = Notice::where('subject', "order:{$first->id}")->where('notifiable_id', $this->people['buyer']->id)->sole();
        $this->switchTo('buyer')->get(route('notices'))->assertOk()->assertSee('Artıq sifariş');
        $this->get(route('notices.open', $notice->id))->assertRedirect(route('orders.show', $first->id));
        $this->assertStringContainsString('Dam örtüyü (B01-001): 50 m² artıqdır, indi cəmi 250 m² lazımdır.', $this->said($this->get(route('orders.show', $first->id))->assertOk()));
        $this->assertSame(['buyer' => ['surplus'], 'manager' => ['surplus', 'surplus']], $this->unread());
        $this->get(route('orders.show', $second->id + 1))->assertOk()->assertDontSee('artıqdır');
        $this->assertTrue($gone->fresh()->isRemoved());
    }

    public function test_an_order_that_is_not_too_much_any_more_needs_nobody(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        [$roof, $brick] = [$this->line('1', '500'), $this->line('2', '1000', more: ['name' => 'Kərpic'])];
        [$first, $second, $bricks] = [$this->ordered($roof, '300'), $this->ordered($roof, '200'), $this->ordered($brick, '1000')];
        $renew = fn (string $quantity, string $ofBrick = '1000') => $this->renewEstimate([$this->row('1', 'Dam örtüyü', $quantity), $this->row('2', 'Kərpic', $ofBrick)]);
        $said = fn (string $number, string $more, string $needed) => "Sifariş № {$number}, Metal MMC. Dam örtüyü (B01-001): {$more} m² artıqdır, indi cəmi {$needed} m² lazımdır";
        $renew('400');
        $this->assertSame(["order:{$second->id}" => $said('2', '100', '400')], $this->surplus());
        // It needs more again, but not all of it.
        $renew('450');
        $this->assertSame(["order:{$second->id}" => $said('2', '50', '450')], $this->surplus());
        // What has come cannot be called off any more. Then it is the order before it that brings too much.
        $this->receive($second, '170');
        $this->assertSame(["order:{$first->id}" => $said('1', '20', '450'), "order:{$second->id}" => $said('2', '30', '450')], $this->surplus());
        $this->receive($second, '30');
        $this->assertSame(["order:{$first->id}" => $said('1', '50', '450')], $this->surplus());

        $renew('250', '700');
        $tooMany = ["order:{$bricks->id}" => 'Sifariş № 3, Metal MMC. Kərpic (B01-002): 300 m² artıqdır, indi cəmi 700 m² lazımdır'];
        $this->assertSame(["order:{$first->id}" => $said('1', '250', '250'), ...$tooMany], $this->surplus());
        // What is spoilt has to be bought once more.
        $this->move($roof, 'silinme', '40', ['place' => 'stock', 'reason' => 'Yağışda korlanıb', 'sure' => 1])->assertSessionHasNoErrors();
        $this->assertSame(["order:{$first->id}" => $said('1', '210', '250'), ...$tooMany], $this->surplus());
        $this->switchTo('buyer')->post(route('orders.cancel', $first->id), ['reason' => 'Smeta azaldı'])->assertSessionHasNoErrors();
        $this->assertSame($tooMany, $this->surplus());
        $this->get(route('orders.show', $first->id))->assertOk()->assertDontSee('artıqdır');
        // In a closed project nobody can call anything off.
        $this->get(route('orders.show', $bricks->id))->assertOk()->assertSee('artıqdır');
        Notice::where('type', 'surplus')->update(['read_at' => null]);
        $this->closeProject()->assertSessionHasNoErrors();
        $this->assertSame([], $this->surplus());
        $this->switchTo('buyer')->get(route('orders.show', $bricks->id))->assertOk()->assertDontSee('artıqdır');
    }

    public function test_a_new_task_calls_the_one_who_has_to_do_it(): void
    {
        $task = $this->task();
        $this->assertSame(['foreman' => ['task']], $this->unread());
        $notice = Notice::sole();
        $this->switchTo('foreman')->get(route('notices.open', $notice->id))->assertRedirect(route('tasks.show', $task->id));
        $this->assertSame([], $this->unread());
        $this->task('manager');
        $this->assertSame([], $this->unread(), 'nobody is told about what they have just done themselves');
    }

    public function test_notifications_are_personal_and_belong_to_projects_one_still_sees(): void
    {
        $this->task();
        $notice = Notice::sole();
        foreach (['manager', 'director', 'buyer'] as $who) {
            $this->switchTo($who)->get(route('notices'))->assertOk()->assertSee('Hələ bildiriş yoxdur')->assertDontSee('Dam örtüyünü yoxla');
            $this->get(route('notices.open', $notice->id))->assertNotFound();
            $this->post(route('notices.read'));
        }
        $this->assertNull($notice->fresh()->read_at);
        $this->project->members()->detach($this->people['foreman']);
        $this->assertSame('', $this->bell('foreman'));
        $this->get(route('notices'))->assertDontSee('Dam örtüyünü yoxla');
        $this->get(route('notices.open', $notice->id))->assertNotFound();
        $this->get('/bildiris/1')->assertNotFound();
    }

    public function test_reading_all_of_them_at_once(): void
    {
        $this->task();
        $this->task(more: ['title' => 'Qapını düzəlt']);
        $this->assertSame('2', $this->bell('foreman'));
        $this->get(route('notices'))->assertSee('Hamısını oxunmuş et');
        $this->post(route('notices.read'))->assertRedirect(route('notices'));
        $this->get(route('notices'))->assertDontSee('Hamısını oxunmuş et')->assertSee('Qapını düzəlt');
        $this->assertSame(0, Notices::unread($this->people['foreman']));
    }

    public function test_people_without_work_here_have_no_bell(): void
    {
        $this->assertSame('no bell', $this->bell('admin'));
        // The customer is asked about materials.
        foreach (['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'customer'] as $who) {
            $this->assertSame('', $this->bell($who));
        }
    }
}
