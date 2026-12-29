<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Notice;
use App\Models\User;
use App\Support\Approval\Clearance;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\ChecksSchedule;
use Tests\TestCase;

/** Step 16: who is told what about the questions to the customer. A notice is read hours later, and it has to be true then. */
class ApprovalNoticesTest extends TestCase
{
    use ChecksSchedule, RefreshDatabase;

    /** @return array<string, string> what the bell tells each person now, for one kind of notice */
    private function bells(string $type): array
    {
        $names = array_flip(array_map(fn (User $person) => $person->id, $this->people));

        return Notice::where('type', $type)->whereNull('read_at')->get()->mapWithKeys(fn (Notice $notice) => [$names[$notice->notifiable_id] => $notice->data['text']])->sortKeys()->all();
    }

    private function state(EstimateLine|ExtraMaterial $item): string
    {
        return Clearance::in($this->project->fresh(), [$item])->state($item);
    }

    /** Sent on Monday. It is Tuesday, and there is no answer yet. @param array<string, string> $more what is said of the product */
    private function unanswered(array $more = []): Approval
    {
        $this->people['customer']->update(['full_name' => 'Rauf Əliyev', 'phone' => '+994 50 111 22 33']);
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100'), more: $more));
        $this->travelTo('2027-02-23 09:00');
        $this->switchTo('manager')->get(route('home'));

        return $approval;
    }

    /** The administrator opens the card of this person and saves it with something else in it. */
    private function saveCard(string $who, array $more): void
    {
        $person = $this->people[$who]->fresh();
        $projects = $person->memberProjects()->pluck('projects.id')->all();
        $this->switchTo('admin')->put(route('users.update', $person->id), [
            'full_name' => $person->full_name, 'username' => $person->username, 'phone' => $person->phone, 'is_active' => $person->is_active ? '1' : null,
            'roles' => $person->roles()->pluck('role')->all(), 'projects' => $projects, 'had' => implode(',', $projects), ...$more,
        ])->assertRedirect(route('users'));
    }

    /** Somebody opens the draft, writes something else into it and saves it. */
    private function correct(Approval $approval, string $who, array $more): void
    {
        $version = $this->switchTo($who)->versionOf($url = route('approvals.edit', $approval->id));
        $this->put($url, [...$this->approvalForm($approval->items()->first()->item(), '100', $more), 'version' => $version])->assertSessionHas('success', 'Saxlanıldı.');
    }

    // ---- while the customer is waited for

    /** The manager may have to ask by phone, so the reminder has the name and the number that stand on the card now. */
    public function test_the_manager_is_told_whom_to_call(): void
    {
        $this->unanswered();
        $this->assertStringEndsWith('hələ baxmayıb. Nümayəndə: Rauf Əliyev +994 50 111 22 33', $this->bells('approval_due')['manager']);
        $this->saveCard('customer', ['phone' => '+994 55 999 88 77']);
        $this->assertStringEndsWith('Nümayəndə: Rauf Əliyev +994 55 999 88 77', $this->bells('approval_due')['manager']);
        $this->saveCard('customer', ['full_name' => 'Rauf Quliyev']);
        $this->assertStringEndsWith('Nümayəndə: Rauf Quliyev +994 55 999 88 77', $this->bells('approval_due')['manager']);
    }

    /** There is room for 250 letters in a notice. However long the product is called, neither the phone nor the day of the customer is cut off. */
    public function test_a_long_name_of_a_product_leaves_room_for_what_matters(): void
    {
        $this->unanswered(['product' => 'Keramoqranit döşəmə plitəsi, sürüşməyə davamlı, cilalanmış, pilləkənlər və giriş meydançaları üçün', 'brand' => 'Marazzi', 'model' => 'Grande Marble Look M37R', 'colour' => 'Statuario ağ, boz damarlı', 'size' => '120 × 60 × 0,9 sm']);
        $this->assertStringEndsWith('Nümayəndə: Rauf Əliyev +994 50 111 22 33', $this->bells('approval_due')['manager']);
        $this->assertStringEndsWith('qərarınız 01.03.2027 tarixinə qədər lazımdır', $this->bells('approval_ask')['customer']);
    }

    /** Whether the customer has looked at the question decides what the manager says on the phone. Nobody has looked at a question that was taken back before it opened. */
    public function test_the_manager_learns_at_once_that_the_customer_has_looked(): void
    {
        $approval = $this->unanswered();
        $look = fn (Approval $approval) => $this->switchTo('customer')->get(route('cabinet.approval', [$this->project->id, $approval->id]))->assertOk();
        $look($approval);
        $this->assertNotNull($approval->refresh()->seen_at);
        $this->assertStringContainsString('baxıb: Rauf Əliyev. Nümayəndə', $this->bells('approval_due')['manager']);

        $other = $this->sendToCustomer($this->askCustomer($this->line('15', '100')));
        $this->meanwhile(fn () => Approval::whereKey($other->id)->update(['status' => 'cancelled']), 'select * from "approvals" where "project_id" = ? and "sent_at" is not null');
        $look($other);
        $this->assertSame(['cancelled', null], [$other->refresh()->status, $other->seen_at]);
    }

    /** Whoever may answer is asked, and whoever has to see to it is told whom to call. When the team changes, that changes on the same day. */
    public function test_people_who_come_and_go_have_what_concerns_them(): void
    {
        $this->unanswered();
        $told = fn (): array => [array_keys($this->bells('approval_ask')), array_map(fn (string $text) => Str::afterLast($text, '. '), $this->bells('approval_due'))];
        [$call, $nobody] = ['Nümayəndə: Rauf Əliyev +994 50 111 22 33', 'Cavab verəcək nümayəndə seçilməyib'];
        $this->assertSame([['customer'], ['manager' => $call]], $told());
        foreach ([
            'the customer leaves the project' => [fn () => $this->saveCard('customer', ['projects' => []]), [], ['manager' => $nobody]],
            'and comes back without the tick' => [fn () => $this->saveCard('customer', ['projects' => [$this->project->id]]), [], ['manager' => $nobody]],
            'the tick is given' => [fn () => $this->represent('customer'), ['customer'], ['manager' => $call]],
            'the customer is switched off' => [fn () => $this->saveCard('customer', ['is_active' => null]), [], ['manager' => $nobody]],
            'and on again' => [fn () => $this->saveCard('customer', ['is_active' => '1']), ['customer'], ['manager' => $call]],
            'the manager leaves the project' => [fn () => $this->saveCard('manager', ['projects' => []]), ['customer'], ['director' => $call]],
            'and comes back' => [fn () => $this->saveCard('manager', ['projects' => [$this->project->id]]), ['customer'], ['manager' => $call]],
            'the tick is taken away' => [fn () => $this->represent(), [], ['manager' => $nobody]],
        ] as $what => [$happens, $asked, $warned]) {
            $happens();
            $this->assertSame([$asked, $warned], $told(), $what);
        }
    }

    /** Whoever has left does not see the project any more, and perhaps nobody else opens a page on that day. The first page after midnight is enough, also for one who has been here since the evening. */
    public function test_a_customer_who_has_left_is_rid_of_the_reminder_with_the_first_page_of_the_day(): void
    {
        $this->unanswered();
        $this->travelTo('2027-02-23 23:58');
        $this->switchTo('customer')->get(route('home'));
        $this->project->members()->detach($this->people['customer']);
        $this->travelTo('2027-02-24 00:02');
        $this->get(route('home'));
        $this->assertSame([], $this->bells('approval_ask'));
        $this->assertStringEndsWith('Cavab verəcək nümayəndə seçilməyib', $this->bells('approval_due')['manager']);
    }

    // ---- what the reminder to buy says about it

    /** The buyer reads there what to do next, so the words follow the question: written, extended, deleted, refused, begun again, taken back. */
    public function test_the_reminder_to_buy_says_where_the_question_stands(): void
    {
        [$item, $far] = [$this->line('5', '100'), $this->line('6', '100', 'B02')];
        $this->inForce($item, '100', '2027-03-01', '2027-03-20', ['delivery_days' => '4']);
        $this->demandApproval();
        $this->represent('customer');
        $stands = fn (): string => Str::betweenFirst($this->bells('purchase')['buyer'], 'Sifarişçinin təsdiqi yoxdur: ', '.');
        $this->assertSame('sorğu göndərilməyib', $stands());
        $draft = $this->askCustomer($item);
        $this->assertSame('sorğu hazırlanır', $stands());
        $this->dropQuestion($draft)->assertSessionHas('success');
        $this->assertSame('sorğu göndərilməyib', $stands());
        // The question about the other building takes this one in.
        $approval = $this->askCustomer($far);
        $this->assertSame('sorğu göndərilməyib', $stands());
        $this->correct($approval, 'buyer', ['lines' => [$item->ref() => ['on' => '1', 'quantity' => '100']]]);
        $this->assertSame('sorğu hazırlanır', $stands());
        $this->customerSays($this->sendToCustomer($approval), 'refused', ['comment' => 'Başqa rəng istəyirik'])->assertSessionHasNoErrors();
        $this->assertSame('rədd edilib', $stands());
        $this->switchTo('buyer')->post(route('approvals.renew', $approval->id))->assertSessionHas('success');
        $this->assertSame('sorğu hazırlanır', $stands());
        $this->customerSays($next = $this->sendToCustomer($approval->versions()->first()))->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('approvals.cancel', $next->id), ['reason' => 'Bu rəng daha buraxılmır'])->assertSessionHas('success');
        $this->assertSame('sorğu ləğv edilib', $stands());
    }

    /** The customer wants to agree to whatever is bought for a work. What is only tried out in the schedule, and a work that has left it, stop nobody from buying. */
    public function test_only_the_schedule_in_force_asks_for_an_agreement(): void
    {
        [$work, $tiles] = [$this->work('30', '100'), $this->line('31', '100', more: ['name' => 'Kafel', 'kind' => 'material'])];
        $this->inForce($tiles, '50', '2027-03-01', '2027-03-20', ['delivery_days' => '3']);
        $this->switchTo('manager')->post(route('approvals.rule', $this->project->id), ['movqe' => $work->ref()])->assertSessionHas('success');
        $asks = fn (): array => [$this->state($tiles), str_contains($this->bells('purchase')['buyer'], 'Sifarişçinin təsdiqi yoxdur')];
        $task = $this->planned($work, '100', '2027-03-08', '2027-03-20');
        $this->putMaterial($task, $tiles, ['quantity' => '40', 'delivery_days' => '2'])->assertSessionHasNoErrors();
        $this->assertSame(['free', false], $asks());
        $this->approveSchedule('Kafel vurulması')->assertSessionHasNoErrors();
        $this->assertSame(['none', true], $asks());
        $this->leave($task)->assertSessionHasNoErrors();
        $this->assertSame(['none', true], $asks());
        $this->approveSchedule('Kafel vurulmayacaq')->assertSessionHasNoErrors();
        $this->assertSame(['free', false], $asks());
    }

    // ---- whoever prepares a question

    /** Several people prepare it. All of them learn why it came back, and once one of them has corrected it nobody is called to it any more. */
    public function test_a_question_that_came_back_is_corrected_by_one_for_all(): void
    {
        $this->people['rena'] = $this->person('rena', [Role::Buyer]);
        $this->project->members()->attach($this->people['rena']);
        // The director has begun it, and one of the two buyers hands it in.
        $approval = $this->askCustomer($this->line('14', '100'), who: 'director');
        $this->switchTo('rena')->post(route('approvals.check', $approval->id))->assertSessionHas('success');
        $this->switchTo('manager')->post(route('approvals.back', $approval->id), ['reason' => 'Rəngini yazın'])->assertSessionHas('success');
        $this->assertSame(array_fill_keys(['buyer', 'director', 'rena'], 'Təsdiq sorğusu № 1: Rəngini yazın'), $this->bells('approval_back'));
        $this->correct($approval, 'rena', ['colour' => 'Bej']);
        $this->post(route('approvals.check', $approval->id))->assertSessionHas('success');
        $this->assertSame(['check', []], [$approval->refresh()->status, $this->bells('approval_back')]);
    }

    /** The company takes an agreement back while the site waits for the material. The bell does not put that into the mouth of the customer, and the project says that another question is needed, although no rule demands one. */
    public function test_an_agreement_that_the_company_takes_back(): void
    {
        $approval = $this->agreed($item = $this->line('14', '100'));
        $this->decided($item, '80');
        $isMissing = fn (): bool => str_contains($this->page('projects.show', $this->project->id, 'buyer'), '1 sorğu hazırlanmalıdır');
        $this->assertFalse($isMissing());
        $this->switchTo('manager')->post(route('approvals.cancel', $approval->id), ['reason' => 'Bu məhsul daha buraxılmır'])->assertSessionHas('success');
        $bell = $this->page('notices', [], 'buyer');
        $this->assertStringContainsString('Təsdiq sorğusunun nəticəsi Təsdiq sorğusu № 1: Ləğv edilib. Bu məhsul daha buraxılmır', $bell);
        $this->assertStringNotContainsString('Sifarişçinin', $bell);
        $this->assertTrue($isMissing());
        $this->askAgain($approval);
        $this->assertFalse($isMissing());
    }

    /** One question may be about several works: the one that has to order first sets the day. What is on the site already waits for no answer. */
    public function test_the_day_for_the_answer_is_that_of_the_first_need_that_is_still_open(): void
    {
        // The tiles of the second building are needed later, but they are thirty days on their way.
        [$first, $second] = [$this->line('5', '100', more: ['name' => 'Kafel']), $this->line('6', '100', 'B02', ['name' => 'Kafel'])];
        $this->inForce($first, '100', '2027-04-05', '2027-04-20', ['delivery_days' => '2']);
        $this->inForce($second, '100', '2027-04-12', '2027-04-24', ['delivery_days' => '30']);
        $proposed = fn (EstimateLine $item) => $this->switchTo('buyer')->get(route('approvals.create', [$this->project->id, 'movqe' => $item->ref()]))->assertOk();
        $proposed($first)->assertSee('value="2027-03-08"', false)->assertSee('“Kafel” işi: material 12.04.2027 tarixinə sahədə olmalıdır');

        // The first floor has its parquet, the second one needs it in May.
        $parquet = $this->line('7', '200', more: ['name' => 'Parket']);
        $this->inForce($parquet, '100', '2027-03-01', '2027-03-13', ['delivery_days' => '3', 'title' => 'Birinci mərtəbə']);
        $this->inForce($parquet, '100', '2027-05-03', '2027-05-15', ['delivery_days' => '3', 'title' => 'İkinci mərtəbə']);
        $this->receive($this->ordered($parquet, '100'), '100');
        $proposed($parquet)->assertSee('value="2027-04-29"', false)->assertSee('“İkinci mərtəbə” işi: material 03.05.2027 tarixinə sahədə olmalıdır');
    }

    // ---- rules

    /** The manager is called to a rule only when it asks for nothing any more. An extra material keeps the section of its work alive, and beside the whole project a section says nothing of its own. */
    public function test_a_rule_that_still_asks_for_something_is_not_called_lost(): void
    {
        $this->line('1', '100');
        $work = $this->line('30', '100', more: ['name' => 'Kafel vurulması', 'section' => 'Kafel işləri']);
        $extra = $this->requestForm($work, '200', ['movqe' => null, 'name' => 'Kafel yapışqanı', 'unit' => 'kq', 'site_id' => $work->site_id, 'extra_reason' => 'Kafel üçün', 'esas' => $work->ref()]);
        $this->switchTo('foreman')->post(route('requests.create', $this->project->id), $extra)->assertSessionHasNoErrors();
        $ask = function (array $form): void {
            $version = $this->switchTo('manager')->versionOf($url = route('approvals.rules', $this->project->id));
            $this->post($url, ['version' => $version, 'ticked' => ['Dam işləri', 'Kafel işləri'], ...$form])->assertSessionHas('success');
        };
        $ask(['whole' => '1']);
        // The new estimate has another name for the roof, and of the tiles only the work.
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->renewEstimate([$this->row('1', 'Dam örtüyü', '100', ['section' => 'Dam örtüyü işləri']), $this->row('30', 'Kafel vurulması', '100', ['section' => 'Kafel işləri', 'kind' => 'İş', 'purchase_price' => null])]);
        $this->assertSame([], $this->bells('approval_rule'));
        $ask([]);
        $this->assertSame(['manager' => '“Dam işləri”: smetada bu bölmə üzrə material yoxdur. Adı dəyişibsə, sifarişçinin təsdiqi üçün yeni adı ilə seçilməlidir'], $this->bells('approval_rule'));
        $this->assertSame(['work', 'none'], [$work->refresh()->kind, $this->state(ExtraMaterial::sole())]);
    }

    // ---- what comes

    /** A delivery brings several materials. The buyer and the manager read in one message what is another product and what nobody has agreed to, and whoever works with the papers finds the same at every line. */
    public function test_one_message_tells_of_everything_in_a_delivery_that_was_not_agreed_to(): void
    {
        [$tiles, $paint, $glue] = [$this->line('1', '100', more: ['name' => 'Kafel']), $this->line('2', '100', 'B02', ['name' => 'Boya']), $this->line('3', '100', more: ['name' => 'Yapışqan'])];
        $this->demandApproval();
        $this->agreed($tiles, '60');
        $this->agreed($paint, '50', ['product' => 'Boya', 'brand' => 'Tikkurila', 'model' => null]);
        $order = $this->buy([[$this->decided($tiles, '60'), '60', '9'], [$this->decided($paint, '50'), '50', '9']]);
        $receipt = $this->startReceipt($order);
        // The glue is in the van as well, although it was not ordered.
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $glue->ref(), 'quantity' => '5', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSays(['Sifarişçinin təsdiqlədiyi: Kafel, Marazzi X-200', 'Sifarişçinin təsdiqlədiyi: Boya, Tikkurila', 'Sifarişçi bu materialı təsdiqləməyib'], $this->page('receipts.show', $receipt->id, 'storekeeper'));
        $came = [['quantity' => '60', 'fits' => '0', 'misfit' => 'Rəngi tünddür'], ['quantity' => '50', 'fits' => '1'], ['quantity' => '5']];
        $this->post(route('receipts.save', $receipt->id), ['action' => 'post', 'confirm_unagreed' => '1', 'lines' => array_combine($receipt->lines()->orderBy('id')->pluck('id')->all(), $came)])->assertSessionHasNoErrors();
        $said = "{$receipt->refresh()->title()}. Kafel: təsdiqlənmiş məhsuldan fərqlənir (Rəngi tünddür); Yapışqan: sifarişçinin təsdiqi yoxdur";
        $this->assertSame(['buyer' => $said, 'manager' => $said], $this->bells('misfit'));
        foreach (['director', 'manager', 'buyer', 'storekeeper'] as $who) {
            $this->assertSays(['məhsuldan (Kafel, Marazzi X-200) fərqlənir: Rəngi tünddür', 'məhsula uyğundur: Boya, Tikkurila'], $this->page('receipts.show', $receipt->id, $who));
            $this->assertSays(['Kafel, Marazzi X-200', 'Boya, Tikkurila'], $this->page('orders.show', $order->id, $who));
        }
    }

    // ---- the step itself

    /** Taken back and put in again, the step counts its questions from the first number. Nobody may find the photos and notices of the former ones there, and everything else stays. */
    public function test_the_step_taken_back_leaves_nothing_of_its_questions(): void
    {
        $item = $this->line('14', '100');
        $this->ask($item, '10', ['photo' => $this->picture()]);
        $approval = $this->askCustomer($item);
        $this->post(route('approvals.attach', [$approval->id, $approval->options->first()->id]), ['files' => [$this->picture()]])->assertSessionHasNoErrors();
        $this->represent('customer');
        $this->sendToCustomer($approval);
        $left = fn (): array => [DB::table('attachments')->orderBy('id')->pluck('attachable_type')->all(), DB::table('notifications')->orderBy('type')->pluck('type')->all()];
        $this->assertSame([['request_line', 'approval_option'], ['approval_ask', 'request']], $left());
        $step = require database_path('migrations/2026_12_25_000001_create_approval_tables.php');
        $step->down();
        $this->assertSame([['request_line'], ['request']], $left());
        $step->up();
        $this->assertSame(0, Approval::count());
    }
}
