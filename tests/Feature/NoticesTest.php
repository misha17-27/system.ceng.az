<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ExtraMaterial;
use App\Models\Invoice;
use App\Models\MaterialRequest;
use App\Models\Notice;
use App\Support\Notices;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->assertSame('no bell', $this->bell('customer'));
        $this->assertSame('no bell', $this->bell('admin'));
        foreach (['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance'] as $who) {
            $this->assertSame('', $this->bell($who));
        }
    }
}
