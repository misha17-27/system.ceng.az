<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\Notice;
use App\Models\ReceiptLine;
use App\Models\StockMovement;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use RuntimeException;
use Tests\BuildsProject;
use Tests\TestCase;

/** The bell: who is told about what, and when it falls silent. */
class NoticesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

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
        $this->get(route('notices'))->assertOk()->assertSeeInOrder(['Yeni material sifarişi', $line->request->title().', Foreman', 'Məktəb', '23.12.2026 10:00', 'Yeni']);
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
        $this->volume($this->drawing(), $line, '120');
        [$order, $works, $materials] = [$this->ordered($line, '10', more: ['excess_reason' => 'Ehtiyat'])->id, "schedule:{$this->project->id}", "materials:{$this->project->id}"];
        [$approval, $draft, $receipt] = [$this->sendToCustomer($this->askCustomer($line))->id, $this->askCustomer($this->line('2', '100'))->id, $this->bring($line, '1', '10')->id];
        // One of every kind for one person, who gets a new role again and again.
        $subjects = ['request' => "request:{$request}", 'report' => "report:{$report}", 'returned' => "report:{$report}", 'due' => "invoice:{$invoice}", 'late' => "invoice:{$invoice}", 'extra' => "extras:{$this->project->id}", 'task' => "task:{$task}",
            'tender' => "tender:{$tender->id}", 'offer' => "offer:{$offer}", 'offer_back' => "offer:{$offer}", 'offer_ok' => "offer:{$offer}", 'contract' => "contract:{$tender->id}", 'difference' => "difference:{$this->project->id}/s{$line->id}", 'preparation' => "preparations:{$this->project->id}/{$this->people['estimator']->id}",
            'work_start' => $works, 'work_late' => $works, 'work_material' => $materials, 'purchase' => $materials, 'delivery' => "order:{$order}",
            'approval_ask' => "decision:{$this->project->id}/{$approval}", 'approval_due' => "approval:{$approval}", 'approval_check' => "approval:{$draft}", 'approval_back' => "approval:{$draft}", 'approval_answer' => "approval:{$approval}", 'approval_rule' => "approval_rules:{$this->project->id}", 'misfit' => "receipt:{$receipt}"];
        $this->assertSame(array_keys(Notice::TYPES), array_keys($subjects));
        Notice::query()->delete();
        $person = $this->people['estimator'];
        foreach ($subjects as $type => $subject) {
            Notices::tell($type, $subject, $this->project, [$person], "Söz: {$type}.");
        }
        $this->assertSame(26, Notice::where('notifiable_id', $person->id)->count());
        [$offers, $early, $plan] = [['tender', 'offer', 'offer_back', 'offer_ok', 'contract', 'difference'], ['request', 'report', 'returned', 'extra', 'task', 'preparation'], ['work_start', 'work_late', 'work_material', 'purchase']];
        // The question itself goes to the customer alone.
        [$staff, $answers] = [array_values(array_diff(array_keys($subjects), ['approval_ask'])), ['approval_due', 'approval_answer', 'misfit']];
        foreach ([
            [Role::Director, $staff], [Role::Manager, $staff],
            [Role::Estimator, [...$early, ...$offers, ...$plan, ...$answers]], [Role::Foreman, [...$early, ...$plan, ...$answers]],
            [Role::Buyer, ['request', 'due', 'late', 'extra', 'task', 'preparation', 'delivery', 'approval_check', 'approval_back', ...$plan, ...$answers]], [Role::Storekeeper, ['request', 'extra', 'task', 'preparation', 'delivery', ...$plan, ...$answers]], [Role::Finance, ['due', 'late', 'extra', 'task', 'contract', 'preparation', 'delivery', 'misfit', ...$plan]],
            [Role::Customer, ['approval_ask']],
        ] as [$role, $types]) {
            $person->setRoles([$role->value]);
            Notice::where('notifiable_id', $person->id)->update(['read_at' => null]);
            $this->assertSame(count($types), Notices::unread($person), $role->value);
            // The reminders are left as they are today.
            $page = $this->switchTo($person)->withSession(array_fill_keys(['reminded_on', 'tenders_on', 'warned_on'], today()->format('Y-m-d')))->get(route('notices'))->assertOk();
            foreach (Notice::where('notifiable_id', $person->id)->get() as $notice) {
                $listed = in_array($notice->type, $types, true);
                $listed ? $page->assertSee("Söz: {$notice->type}.") : $page->assertDontSee("Söz: {$notice->type}.");
                $this->followingRedirects()->get(route('notices.open', $notice->id))->assertStatus($listed ? 200 : 404);
            }
        }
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
