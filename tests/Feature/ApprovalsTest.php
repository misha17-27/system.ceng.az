<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\ApprovalOption;
use App\Models\Attachment;
use App\Models\ExtraMaterial;
use App\Models\LogEntry;
use App\Models\MaterialRequestLine;
use App\Models\Notice;
use App\Models\Project;
use App\Models\User;
use App\Support\Estimate\Estimates;
use App\Support\Notices;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\AsksAssistant;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 16: the customer is asked about a material, answers in the cabinet or on paper, and what was sent and said stays as it was. */
class ApprovalsTest extends TestCase
{
    use AsksAssistant, BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-05 10:00');
        $this->buildProject();
        $this->people['customer']->update(['full_name' => 'Rauf Əliyev', 'phone' => '+994 50 111 22 33']);
        $this->people['manager']->update(['full_name' => 'Elvin Məmmədov', 'phone' => '+994 50 444 55 66']);
    }

    /** @return array<string, list<string>> unread types by person */
    private function unread(): array
    {
        $names = array_flip(array_map(fn (User $user) => $user->id, $this->people));

        return Notice::whereNull('read_at')->orderBy('type')->get()->groupBy(fn (Notice $notice) => $names[$notice->notifiable_id])->map(fn ($notices) => $notices->pluck('type')->all())->sortKeys()->all();
    }

    private function cabinet(Approval $approval): string
    {
        return route('cabinet.approval', [$approval->project_id, $approval->id]);
    }

    private function attach(Approval $approval, array $files, ?ApprovalOption $option = null, string $who = 'buyer')
    {
        return $this->switchTo($who)->post(route('approvals.attach', [$approval->id, ($option ?? $approval->options->first())->id]), ['files' => $files]);
    }

    // ---- from the buyer to the customer and back

    /** The voice assistant says what the page shows, and to the foreman only what the customer has got. */
    public function test_the_assistant_says_what_the_customer_was_asked(): void
    {
        $this->allow('foreman', 'buyer');
        $this->represent('customer');
        $page = "\n\nSəhifə: ".route('approvals', $this->project->id);
        $this->assertSame("Açıq layihələrdə sifarişçi üçün sorğu yazılmayıb.{$page}", $this->asks('buyer', 'approvals'));
        $this->assertSame("Sifarişçi üçün sorğu yazılmayıb.{$page}", $this->asks('buyer', 'approvals', ['project' => 'L-001']));
        $approval = $this->askCustomer($this->line('14', '100'), '100', ['decide_by' => '2027-01-12']);
        // "Sent to the customer" is said only to whoever does not hear of a draft.
        $says = fn (string $facts, string $heading = 'Sifarişçiyə göndərilən sorğular') => "{$heading}:\n- № 1. Kafel, Marazzi X-200, L-001 Məktəb: {$facts}, B01, 100 m²{$page}";
        $this->assertSame($says('qaralama, hələ göndərilməyib', 'Sifarişçi üçün sorğular'), $this->asks('buyer', 'approvals'));
        $this->assertSame("Açıq layihələrdə sifarişçiyə sorğu göndərilməyib.{$page}", $this->asks('foreman', 'approvals'));
        $this->sendToCustomer($approval);
        $this->assertSame($says('göndərilib, cavab 12.01.2027 tarixinə qədər lazımdır'), $this->asks('foreman', 'approvals', ['project' => 'L-001']));
        $this->travelTo('2027-01-14 10:00');
        $this->assertSame($says('göndərilib, cavab 12.01.2027 tarixinə qədər lazımdır, 2 gün gecikir', 'Sifarişçi üçün sorğular'), $this->asks('director', 'approvals'));
        // Nobody of the customer can answer any more: the page warns of it, and so does the assistant.
        $may = fn (bool $may) => $this->project->members()->updateExistingPivot($this->people['customer']->id, ['may_approve' => $may]);
        $may(false);
        $this->assertStringStartsWith("Sifarişçi tərəfdən təsdiq edən şəxs seçilməyib. Cavabı yalnız kağız üzərində almaq olar.\n\nSifarişçiyə göndərilən sorğular:\n", $this->asks('foreman', 'approvals'));
        $may(true);
        $this->customerSays($approval, 'refused', ['comment' => 'Rəngi uyğun deyil'])->assertSessionHasNoErrors();
        $this->assertSame($says('rədd edilib, 14.01.2027, sifarişçi yazıb: Rəngi uyğun deyil'), $this->asks('foreman', 'approvals'));
        // The site has asked for something that the customer has to agree to, and nobody has asked the customer. The foreman cannot do anything about it.
        $this->project->approvalRules()->forceCreate(['estimate_line_id' => ($line = $this->line('15', '40'))->id, 'user_id' => $this->people['manager']->id]);
        $this->ask($line, '5', ['needed_on' => '2027-01-20']);
        $this->assertStringContainsString("\n\nSorğu hazırlanmalıdır, təsdiqsiz almaq olmaz:\n- {$line->code()} {$line->name}: 20.01.2027 tarixinə lazımdır, sorğu yoxdur\n\n", $this->asks('buyer', 'approvals'));
        $this->assertStringNotContainsString('hazırlanmalıdır', $this->asks('foreman', 'approvals'));
        // A closed project is told about only when it is named, and then the answer does not say that nobody was asked.
        $this->project->forceFill(['status' => 'closed'])->save();
        $this->assertStringStartsWith("Açıq layihələrdə sifarişçiyə sorğu göndərilməyib.\n", $this->asks('foreman', 'approvals'));
        $this->assertSame($says('rədd edilib, 14.01.2027, sifarişçi yazıb: Rəngi uyğun deyil'), $this->asks('foreman', 'approvals', ['project' => 'L-001']));
    }

    public function test_a_question_goes_from_the_buyer_through_the_manager_to_the_customer(): void
    {
        $this->represent('customer');
        $item = $this->line('14', '100');
        $approval = $this->askCustomer($item, '100', ['colour' => 'Bej', 'size' => '60 × 60 sm', 'spec' => 'Şaxtaya davamlı', 'effect' => 'Dam işləri 12.01.2027 başlaya bilməz', 'decide_by' => '2027-01-12']);
        $this->attach($approval, [$this->picture()])->assertSessionHasNoErrors();
        $this->assertSame(['draft', 1, 1], [$approval->status, $approval->number, $approval->version]);
        $this->assertSame([], $this->unread());

        // The buyer cannot send it. The manager looks first, and gives it back once.
        $this->get(route('approvals.show', $approval->id))->assertSee('Yoxlamaya ver')->assertDontSee('Sifarişçiyə göndər<', false);
        $this->post(route('approvals.send', $approval->id))->assertForbidden();
        $this->post(route('approvals.check', $approval->id))->assertSessionHasNoErrors();
        $this->assertSame(['manager' => ['approval_check']], $this->unread());
        $this->get(route('approvals.show', $approval->id))->assertSee('Layihə rəhbəri yoxlayır')->assertDontSee('Düzəliş et<', false);
        $this->switchTo('manager')->post(route('approvals.back', $approval->id), ['reason' => 'Fotosu aydın deyil'])->assertSessionHasNoErrors();
        $this->assertSame(['buyer' => ['approval_back']], $this->unread());
        $this->switchTo('buyer')->get(route('approvals.show', $approval->id))->assertSee('Düzəlişə qaytarılıb: Fotosu aydın deyil');
        $this->post(route('approvals.check', $approval->id))->assertSessionHasNoErrors();
        $this->sendToCustomer($approval);
        $this->assertSame(['customer' => ['approval_ask']], $this->unread());

        // The customer finds it at once, with everything that is needed for an answer.
        $this->switchTo('customer')->get(route('home'))->assertOk()->assertSee('Sizdən cavab gözlənilir')->assertSee('Kafel, Marazzi X-200')->assertSee('B01, 100 m²')->assertSee('cavab 12.01.2027 tarixinə qədər lazımdır');
        $page = $this->get($this->cabinet($approval))->assertOk();
        foreach (['Kafel', 'Marazzi', 'X-200', 'Bej', '60 × 60 sm', 'Şaxtaya davamlı', '100 m²', 'Cavabınız 12.01.2027 tarixinə qədər lazımdır.', 'Dam işləri 12.01.2027 başlaya bilməz', 'Göndərib: Elvin Məmmədov, +994 50 444 55 66', 'Təsdiq edirəm', 'Dəyişiklik istəyirəm', 'Rədd edirəm'] as $text) {
            $page->assertSee($text);
        }
        $photo = Attachment::sole();
        $page->assertSee(route('files.tile', $photo->id), false);
        $this->assertStringContainsString('foto-'.$photo->id.'.jpg', $this->get(route('files.show', $photo->id))->assertOk()->headers->get('content-disposition'));

        // The staff knows that it was opened, by whom and when.
        $this->switchTo('manager')->get(route('approvals.show', $approval->id))->assertSee('Sifarişçi sorğuya baxıb: Rauf Əliyev, 05.01.2027 10:00.')->assertSee('Cavab verə bilər: Rauf Əliyev (+994 50 111 22 33).');

        $this->travelTo('2027-01-06 11:30');
        $this->customerSays($approval)->assertRedirect(route('cabinet.approvals', $this->project->id))->assertSessionHas('success', 'Qərarınız qeyd olundu: təsdiqlənib.');
        $this->assertSame(['buyer' => ['approval_answer'], 'manager' => ['approval_answer']], $this->unread());
        $this->get(route('home'))->assertDontSee('Sizdən cavab gözlənilir')->assertSee('Materialların təsdiqi: bütün qərarlar');
        $approval->refresh();
        $this->assertSame(['approved', 'approved', $this->people['customer']->id, '2027-01-06 11:30:00', true], [$approval->status, $approval->answer, $approval->decided_by, $approval->decided_at->format('Y-m-d H:i:s'), $approval->options()->sole()->is_chosen]);
        $this->switchTo('buyer')->get(route('approvals.show', $approval->id))->assertSee('Təsdiqlənib: Kafel, Marazzi X-200')->assertSee('Rauf Əliyev');
        $this->assertSame([], array_diff_key($this->unread(), ['manager' => 1]), 'whoever has opened it knows');
        $said = LogEntry::pluck('text')->implode("\n");
        foreach (['Təsdiq sorğusu № 1 yazıldı: Kafel, Marazzi X-200', 'Təsdiq sorğusu № 1 düzəlişə qaytarıldı: Fotosu aydın deyil', 'Təsdiq sorğusu № 1 sifarişçiyə göndərildi: Kafel, Marazzi X-200', 'Təsdiq sorğusu № 1: Təsdiqlənib: Kafel, Marazzi X-200'] as $line) {
            $this->assertStringContainsString($line, $said);
        }
    }

    public function test_the_manager_sends_own_question_at_once(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'), who: 'manager');
        $this->get(route('approvals.show', $approval->id))->assertSee('Sifarişçiyə göndər')->assertDontSee('Yoxlamaya ver');
        $this->sendToCustomer($approval);
        $this->assertSame('sent', $approval->status);
        // Nobody of the customer may answer yet: the page says so, and offers the paper.
        $this->get(route('approvals.show', $approval->id))->assertSee('Sistemdə cavab verə bilən şəxs yoxdur.')->assertSee('Cavabı kağız üzərində almışam');
        $this->assertSame([], $this->unread());
        // Chosen later, the representative is told about what waits already.
        $this->represent('customer');
        $this->assertSame(['customer' => ['approval_ask']], $this->unread());
    }

    /** Only a name says nothing, and there must be time to answer. */
    public function test_a_question_without_a_product_is_not_sent(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'), '100', ['product' => '', 'brand' => '', 'model' => '']);
        $this->assertSame('Dam örtüyü', $approval->name());
        $this->post(route('approvals.check', $approval->id))->assertSessionHasErrors(['project' => '“Dam örtüyü”: hansı məhsul olduğu bilinmir. Markasını, modelini və ya texniki göstəricilərini yazın, ya da foto əlavə edin.']);
        $this->attach($approval, [$this->picture()])->assertSessionHasNoErrors();
        $this->post(route('approvals.check', $approval->id))->assertSessionHasNoErrors();
        $this->travelTo('2027-01-20 10:00');
        $version = $this->switchTo('manager')->versionOf(route('approvals.show', $approval->id));
        $this->post(route('approvals.send', $approval->id), ['version' => $version])->assertSessionHasErrors(['project' => 'Qərar üçün son tarix keçib. “Düzəliş et” düyməsini basın və yeni tarix yazın.']);
        $this->assertSame('check', $approval->refresh()->status);
    }

    public function test_a_question_starts_with_what_the_estimate_and_the_schedule_know(): void
    {
        [$item, $other, $plain] = [$this->line('14', '100', more: ['spec' => 'RAL 7024']), $this->line('3', '40', 'B02', ['spec' => 'RAL 7024']), $this->line('4', '20', 'B02', ['spec' => 'RAL 9003'])];
        $page = $this->switchTo('buyer')->get(route('approvals.create', [$this->project->id, 'movqe' => $item->ref()]))->assertOk();
        $page->assertSee('value="100"', false)->assertSee('value="Dam örtüyü"', false)->assertSee('RAL 7024')->assertSee('value="2027-01-12"', false);
        // The same material of the other building is offered, and only what is described in the same words is ticked.
        $this->assertMatchesRegularExpression("/name=\"lines\[{$other->ref()}\]\[on\]\" value=\"1\"\s+checked/", $page->getContent());
        $this->assertDoesNotMatchRegularExpression("/name=\"lines\[{$plain->ref()}\]\[on\]\" value=\"1\"\s+checked/", $page->getContent());
        $approval = $this->askCustomer($item, '100', ['lines' => [$other->ref() => ['on' => '1', 'quantity' => '40'], $plain->ref() => ['quantity' => '20']]]);
        $this->assertSame([[$item->id, '100.0000'], [$other->id, '40.0000']], $approval->items->map(fn ($row) => [$row->estimate_line_id, $row->quantity])->all());
        $this->switchTo('buyer')->get(route('approvals.show', $approval->id))->assertSeeInOrder(['B01', '100 m²', 'B02', '40 m²', 'Cəmi', '140 m²']);

        // Whoever wants to ask about it again is led to where it goes on.
        $this->get(route('approvals.create', [$this->project->id, 'movqe' => $other->ref()]))->assertRedirect(route('approvals.show', $approval->id));
        $this->post(route('approvals.create', $this->project->id), $this->approvalForm($other, '40'))->assertSessionHasErrors(['lines' => 'B02-003: bu material üzrə sorğu artıq var, № 1. Davamını orada yazın.']);
        $this->assertSame(1, Approval::count());
    }

    public function test_one_question_is_about_one_unit(): void
    {
        [$item, $bags] = [$this->line('14', '100'), $this->line('3', '40', 'B02', ['unit' => 'kq'])];
        $this->switchTo('buyer')->post(route('approvals.create', $this->project->id), $this->approvalForm($item, '100', ['lines' => [$bags->ref() => ['on' => '1', 'quantity' => '40']]]))->assertSessionHasErrors(['lines' => 'Bir sorğuda yalnız eyni ölçü vahidi olan materiallar ola bilər.']);
        $this->post(route('approvals.create', $this->project->id), $this->approvalForm($item, '', ['lines' => [$bags->ref() => ['on' => '1', 'quantity' => 'x']], 'decide_by' => '2027-01-04']))->assertSessionHasErrors(['quantity', 'decide_by']);
        $this->post(route('approvals.create', $this->project->id), $this->approvalForm($item, '100', ['lines' => [$bags->ref() => ['on' => '1', 'quantity' => 'x']]]))->assertSessionHasErrors("lines.{$bags->ref()}.quantity");
        $this->assertSame(0, Approval::count());
    }

    // ---- what the customer may do

    public function test_a_refusal_and_a_change_need_a_reason(): void
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $this->customerSays($approval, 'refused')->assertSessionHasErrors(['comment' => 'Niyə rədd edirsiniz? Qısa yazın.']);
        $this->customerSays($approval, 'changes', ['comment' => '  '])->assertSessionHasErrors(['comment' => 'Nəyi dəyişmək lazımdır? Qısa yazın.']);
        $this->customerSays($approval, 'maybe')->assertSessionHasErrors('answer');
        $this->customerSays($approval, '')->assertSessionHasErrors('answer');
        $this->customerSays($approval, 'changes', ['comment' => 'Daha açıq rəng olsun'])->assertSessionHasNoErrors();
        $this->assertSame(['changes', 'Daha açıq rəng olsun'], [$approval->refresh()->status, $approval->comment]);
        $this->switchTo('buyer')->get(route('approvals.show', $approval->id))->assertSee('Düzəliş tələb olunur')->assertSee('Daha açıq rəng olsun')->assertSee('Yeni versiya hazırla');
    }

    public function test_the_same_answer_twice_is_one_and_another_one_comes_too_late(): void
    {
        $second = $this->person('second', [Role::Customer]);
        $second->memberProjects()->attach($this->project);
        $this->represent('customer', $second);
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $this->customerSays($approval)->assertSessionHas('success');
        $this->customerSays($approval)->assertSessionHas('warning', 'Qərarınız artıq qeyd olunub.');
        $this->customerSays($approval, 'refused', ['comment' => 'Yox'])->assertSessionHasErrors(['project' => 'Bu sorğuya artıq cavab verilib. Təsdiqlənib: Kafel, Marazzi X-200. Səhvdirsə, şirkətə xəbər verin.']);
        $this->customerSays($approval, 'approved', who: $second)->assertSessionHasErrors('project');
        $this->assertSame(['approved', $this->people['customer']->id, null], [$approval->refresh()->status, $approval->decided_by, $approval->comment]);
        $this->assertSame(1, LogEntry::where('text', 'like', '%Təsdiqlənib: Kafel%')->count());
    }

    /** One of several products is chosen, and nothing is chosen beforehand. */
    public function test_the_customer_chooses_one_of_the_products(): void
    {
        $this->represent('customer');
        $approval = $this->askCustomer($item = $this->line('14', '100'));
        foreach (['Vitra' => 'V-10', 'Kale' => 'K-7'] as $brand => $model) {
            $this->switchTo('buyer')->post(route('approvals.option', $approval->id), $form = ['product' => 'Kafel', 'brand' => $brand, 'model' => $model, 'form_key' => $this->key()])->assertSessionHasNoErrors();
            $this->post(route('approvals.option', $approval->id), $form)->assertSessionHas('warning');
        }
        [$ours, $vitra, $kale] = $approval->options()->get()->all();
        $this->sendToCustomer($approval);
        $page = $this->switchTo('customer')->get($this->cabinet($approval))->assertSeeInOrder(['Məhsullardan birini seçin', 'Bizim təklifimiz', 'Vitra', 'Kale']);
        $this->assertDoesNotMatchRegularExpression('/<input type="radio"[^>]*checked/', $page->getContent());
        $this->customerSays($approval)->assertSessionHasErrors(['option' => 'Hansı məhsulu təsdiq edirsiniz? Seçin.']);
        $this->customerSays($approval, more: ['option' => 999999999])->assertSessionHasErrors('option');
        $this->customerSays($approval, more: ['option' => $vitra->id])->assertSessionHasNoErrors();
        $approval = Approval::sole();
        $this->assertSame('Kafel, Vitra V-10', $approval->name());
        $this->assertSame([false, true, false], [$ours->refresh()->is_chosen, $vitra->refresh()->is_chosen, $kale->refresh()->is_chosen]);
        $order = $this->ordered($item, '10');
        $this->get(route('orders.show', $order->id))->assertSee('Kafel, Vitra V-10');
        // The next version begins with the product that was chosen.
        $this->switchTo('buyer')->post(route('approvals.renew', $approval->id))->assertSessionHasNoErrors();
        $this->assertSame(['Vitra', 'Marazzi', 'Kale'], Approval::latest('version')->first()->options->pluck('brand')->all());
    }

    // ---- who sees what

    /** Q22: two representatives, two projects. Each sees and answers only the own one. */
    public function test_two_representatives_of_two_projects(): void
    {
        $school = $this->makeProject('Bağça');
        $this->people['manager']->memberProjects()->attach($school);
        $this->people['buyer']->memberProjects()->attach($school);
        $second = $this->person('second', [Role::Customer]);
        $second->memberProjects()->attach($school);
        $this->represent('customer');
        $this->representIn($school, $second, 'customer');
        $this->assertSame([$second->id], $school->representatives()->modelKeys(), 'only people of this project');

        $here = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $there = $this->sendToCustomer($this->askCustomer($this->line('14', '100', project: $school), more: ['model' => 'Z-9']));
        foreach ([['customer', $here, $there], [$second, $there, $here]] as [$who, $own, $other]) {
            $this->switchTo($who)->get(route('home'))->assertOk()->assertSee($own->name())->assertDontSee($other->name());
            $this->get($this->cabinet($own))->assertOk()->assertSee('Təsdiq edirəm');
            $this->get($this->cabinet($other))->assertNotFound();
            $this->get(route('cabinet.approvals', $other->project_id))->assertNotFound();
            $this->get(route('cabinet.approval', [$own->project_id, $other->id]))->assertNotFound();
            $this->customerSays($other, who: $who)->assertNotFound();
        }
        $this->customerSays($there, who: $second)->assertSessionHasNoErrors();
        $this->assertSame(['sent', 'approved'], [$here->refresh()->status, $there->refresh()->status]);
    }

    public function test_without_the_right_the_customer_sees_and_does_not_answer(): void
    {
        $second = $this->person('second', [Role::Customer]);
        $second->memberProjects()->attach($this->project);
        $this->represent($second);
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $this->switchTo('customer')->get(route('home'))->assertOk()->assertSee('Təsdiq gözləyən materiallar')->assertDontSee('Sizdən cavab gözlənilir');
        $this->get($this->cabinet($approval))->assertOk()->assertDontSee('Təsdiq edirəm')->assertSee('Bu layihədə materialları siz təsdiq etmirsiniz.');
        $this->customerSays($approval)->assertForbidden();
        // The staff looks at the same page, and it does not count as opened by the customer.
        $approval->refresh()->forceFill(['seen_at' => null, 'seen_by' => null])->save();
        foreach (['director', 'manager'] as $who) {
            $this->switchTo($who)->get($this->cabinet($approval))->assertOk()->assertSee('Sifarişçi bu səhifəni belə görür.')->assertDontSee('Təsdiq edirəm');
            $this->customerSays($approval, who: $who)->assertForbidden();
        }
        $this->assertNull($approval->refresh()->seen_at);
        $this->assertSame('sent', $approval->status);
        // Taken away again, the right is gone at once.
        $this->represent();
        $this->customerSays($approval, who: $second)->assertForbidden();
    }

    /** Drafts, remarks and purchase prices are not for the customer, nor are the names that the staff has given to the files. */
    public function test_the_customer_sees_nothing_of_the_inside(): void
    {
        $this->represent('customer');
        $item = $this->line('14', '100', more: ['purchase_price' => '12.77']);
        $approval = $this->askCustomer($item, '100', ['agreed_price' => '25'], who: 'manager');
        $this->attach($approval, [$this->upload('Vitra_alis_18_AZN.pdf', "%PDF-1.4\n%x")], who: 'manager')->assertSessionHasNoErrors();
        $file = Attachment::sole();
        $this->switchTo('buyer')->post(route('approvals.check', $approval->id));
        $this->switchTo('manager')->post(route('approvals.back', $approval->id), ['reason' => 'Daxili qeyd: marja azdır'])->assertSessionHasNoErrors();
        $this->switchTo('customer')->get($this->cabinet($approval))->assertNotFound();
        $this->get(route('cabinet.approvals', $this->project->id))->assertOk()->assertDontSee('Kafel');
        $this->get(route('files.show', $file->id))->assertNotFound();
        $this->customerSays($approval)->assertNotFound();

        $this->sendToCustomer($approval);
        $this->ordered($this->line('15', '100'), '10', '18.33');
        $page = $this->switchTo('customer')->get($this->cabinet($approval))->assertOk()->assertSee('25,00 AZN')->assertSee('Sənəd 1, PDF');
        foreach (['Vitra', 'alis_18', 'marja', '12,77', '18,33'] as $inside) {
            $page->assertDontSee($inside);
        }
        $name = $this->get(route('files.show', $file->id))->assertOk()->headers->get('content-disposition');
        $this->assertStringContainsString("sened-{$file->id}.pdf", $name);
        $this->assertStringNotContainsString('Vitra', $name);
        $this->assertStringContainsString('Vitra_alis_18_AZN.pdf', $this->switchTo('manager')->get(route('files.show', $file->id))->headers->get('content-disposition'));
        // The next version is written: the customer goes on seeing what was sent.
        $this->customerSays($approval, 'changes', ['comment' => 'Başqası'])->assertSessionHasNoErrors();
        $next = $this->askAgain($approval, ['model' => 'X-300']);
        $this->switchTo('customer')->get(route('cabinet.approvals', $this->project->id))->assertSee('X-200')->assertDontSee('X-300');
        $this->get($this->cabinet($next))->assertNotFound();
        // Why the company has taken a question back is its own affair.
        $this->sendToCustomer($next);
        $this->switchTo('manager')->post(route('approvals.cancel', $next->id), ['reason' => 'Təchizatçı aldadıb'])->assertSessionHasNoErrors();
        foreach ([route('cabinet.approvals', $this->project->id), $this->cabinet($next), $this->cabinet($approval)] as $url) {
            $this->switchTo('customer')->get($url)->assertOk()->assertDontSee('aldadıb');
        }
        $this->get($this->cabinet($next))->assertSee('Bu sorğu geri götürülüb, cavab lazım deyil.');
        $this->customerSays($next)->assertSessionHasErrors(['project' => 'Bu sorğu ləğv edilib, cavab lazım deyil.']);
    }

    /** The agreed price is a price of the sale. The buyer writes the question and is not told how much there is between it and the purchase. */
    public function test_the_buyer_does_not_see_the_agreed_price_and_does_not_lose_it(): void
    {
        $item = $this->line('14', '100');
        $approval = $this->askCustomer($item, '100', ['agreed_price' => '25'], who: 'manager');
        $this->assertSame('25.0000', $approval->options->sole()->price);
        foreach ([route('approvals.show', $approval->id), route('approvals.edit', $approval->id), route('approvals.print', $approval->id), route('approvals', $this->project->id)] as $url) {
            $page = $this->switchTo('buyer')->get($url)->assertOk()->assertDontSee('25,00')->assertDontSee('agreed_price');
            $this->assertDoesNotMatchRegularExpression('/<input[^>]*type="text"[^>]*value="25"/', $page->getContent());
        }
        $this->switchTo('buyer')->put($url = route('approvals.edit', $approval->id), [...$this->approvalForm($item, '90'), 'version' => $this->versionOf($url), 'agreed_price' => '99'])->assertSessionHasNoErrors();
        $this->assertSame(['25.0000', '90.0000'], [$approval->options()->sole()->price, $approval->items()->sole()->quantity]);
        $this->switchTo('manager')->get(route('approvals.show', $approval->id))->assertSee('25,00 AZN');
    }

    public function test_pages_and_actions_are_open_only_to_these(): void
    {
        $this->represent('customer');
        $item = $this->line('14', '100');
        $sent = $this->sendToCustomer($this->askCustomer($item));
        $draft = $this->askCustomer($this->line('15', '100'));
        $id = $this->project->id;
        [$sees, $edits, $sends] = [['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper'], ['director', 'manager', 'buyer'], ['director', 'manager']];
        $option = $draft->options->sole()->id;
        $pages = [
            [route('approvals', $id), $sees, 403], [route('approvals.excel', $id), $sees, 403], [route('approvals.show', $sent->id), $sees, 403], [route('approvals.print', $sent->id), $sees, 403],
            [route('approvals.show', $draft->id), $edits, 404], [route('approvals.create', $id), $edits, 403], [route('approvals.edit', $draft->id), $edits, 403], [route('approvals.option', $draft->id), $edits, 403],
            [route('approvals.rules', $id), $sends, 403], [route('approvals.rule', $id), $sends, 403], [route('cabinet.approvals', $id), ['director', 'manager', 'customer'], 403], [$this->cabinet($sent), ['director', 'manager', 'customer'], 403],
        ];
        $actions = [
            ['post', route('approvals.create', $id), $edits], ['put', route('approvals.edit', $draft->id), $edits], ['post', route('approvals.option', $draft->id), $edits], ['put', route('approvals.option.edit', [$draft->id, $option]), $edits],
            ['post', route('approvals.attach', [$draft->id, $option]), $edits], ['post', route('approvals.send', $sent->id), $sends], ['post', route('approvals.back', $draft->id), $sends], ['post', route('approvals.paper', $sent->id), $sends],
            ['post', route('approvals.cancel', $sent->id), $sends], ['post', route('approvals.rules', $id), $sends], ['post', route('approvals.rule', $id), $sends], ['post', $this->cabinet($sent), ['customer']],
        ];
        foreach (array_column(Role::cases(), 'value') as $role) {
            $this->switchTo($role);
            foreach ($pages as [$url, $allowed, $otherwise]) {
                $status = $this->get($url)->getStatusCode();
                // Whoever may see questions at all is told that this one does not exist, and all others that it is not for them.
                $this->assertSame(in_array($role, $allowed, true) ? 200 : ($otherwise === 404 && ! in_array($role, $sees, true) ? 403 : $otherwise), $status, "{$url} for {$role}");
            }
            foreach ($actions as $action) {
                [$method, $url, $allowed] = $action;
                $this->assertSame(! in_array($role, $allowed, true), $this->{$method}($url, $action[3] ?? [])->getStatusCode() === 403, "{$method} {$url} for {$role}");
            }
        }
        $this->assertSame(['sent', 'draft'], [$sent->refresh()->status, $draft->refresh()->status]);
        // Of another project there is nothing at all.
        $this->switchTo($this->person('stranger', array_filter(Role::cases(), fn (Role $role) => $role !== Role::Director)));
        foreach ($pages as [$url]) {
            $this->get($url)->assertNotFound();
        }
        foreach ($actions as [$method, $url]) {
            $this->{$method}($url)->assertNotFound();
        }
    }

    // ---- what was sent stays

    public function test_what_was_sent_does_not_change(): void
    {
        $this->represent('customer');
        $approval = $this->askCustomer($item = $this->line('14', '100'));
        $this->attach($approval, [$this->picture()])->assertSessionHasNoErrors();
        $this->sendToCustomer($approval);
        $before = Approval::with(['options.attachments', 'items'])->find($approval->id)->toArray();
        [$option, $file] = [$approval->options()->sole()->id, Attachment::sole()->id];
        $this->switchTo('manager');
        foreach ([
            ['put', route('approvals.edit', $approval->id), $this->approvalForm($item, '500')], ['post', route('approvals.option', $approval->id), ['brand' => 'x', 'form_key' => $this->key()]],
            ['put', route('approvals.option.edit', [$approval->id, $option]), ['brand' => 'x']], ['delete', route('approvals.option.edit', [$approval->id, $option]), []],
            ['post', route('approvals.attach', [$approval->id, $option]), ['files' => [$this->picture('b.jpg')]]], ['delete', route('approvals.detach', [$approval->id, $file]), []], ['post', route('approvals.check', $approval->id), []], ['post', route('approvals.back', $approval->id), ['reason' => 'x']],
        ] as [$method, $url, $data]) {
            $this->{$method}($url, $data)->assertRedirect(route('approvals.show', $approval->id))->assertSessionHas('warning', 'Sorğunun vəziyyəti: Göndərilib. Onu indi dəyişmək olmaz.');
        }
        $this->delete(route('approvals.drop', [$this->project->id, $approval->id]))->assertSessionHasErrors('project');
        $this->assertEquals($before, Approval::with(['options.attachments', 'items'])->find($approval->id)->toArray());
        // Sent twice, it is sent once.
        $this->post(route('approvals.send', $approval->id))->assertSessionHasNoErrors();
        $this->assertSame(1, LogEntry::where('text', 'like', '%sifarişçiyə göndərildi%')->count());
    }

    /** The manager sends what stood on the page, and nothing that came after it. */
    public function test_what_was_changed_meanwhile_is_not_sent_unseen(): void
    {
        $approval = $this->askCustomer($item = $this->line('14', '100'));
        $page = route('approvals.show', $approval->id);
        foreach ([
            fn () => $this->attach($approval, [$this->picture()])->assertSessionHasNoErrors(),
            fn () => $this->post(route('approvals.option', $approval->id), ['brand' => 'Vitra', 'form_key' => $this->key()])->assertSessionHasNoErrors(),
            fn () => $this->put($url = route('approvals.edit', $approval->id), [...$this->approvalForm($item, '500'), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors(),
        ] as $change) {
            $version = $this->switchTo('manager')->versionOf($page);
            $this->switchTo('buyer');
            $change();
            $this->switchTo('manager')->post(route('approvals.send', $approval->id), ['version' => $version])->assertSessionHasErrors(['project' => 'Bu arada başqa əməkdaş sorğunu dəyişib. Yoxlayın və yenidən göndərin.']);
        }
        $this->assertSame('draft', $approval->refresh()->status);
        $this->sendToCustomer($approval);
        $this->assertSame('sent', $approval->status);
    }

    public function test_a_second_press_makes_nothing_twice(): void
    {
        $item = $this->line('14', '100');
        $form = $this->approvalForm($item, '100');
        $this->switchTo('buyer')->post(route('approvals.create', $this->project->id), $form)->assertSessionHas('success');
        $this->post(route('approvals.create', $this->project->id), $form)->assertSessionHas('warning', 'Bu sorğu artıq yazılıb, təkrar yazılmadı.');
        $approval = Approval::sole();
        $this->attach($approval, [$this->picture()])->assertSessionHas('success', 'Fayl əlavə edildi.');
        $this->attach($approval, [$this->picture()])->assertSessionHas('warning', 'Bu fayl artıq əlavə edilib.');
        $this->assertSame(1, Attachment::count());
        $this->sendToCustomer($approval);
        $this->represent('customer');
        $this->customerSays($approval, 'refused', ['comment' => 'Yox'])->assertSessionHasNoErrors();
        foreach (['buyer', 'manager'] as $who) {
            $this->switchTo($who)->post(route('approvals.renew', $approval->id))->assertRedirect(route('approvals.edit', Approval::max('id')));
        }
        $this->assertSame([1, 2], Approval::orderBy('version')->pluck('version')->all());
        $next = Approval::latest('version')->first();
        $this->assertSame(2, Attachment::count(), 'the photo goes on in a copy of its own');
        foreach ([1, 2] as $time) {
            $this->dropQuestion($next, 'manager')->assertRedirect(route('approvals', $this->project->id))->assertSessionHasNoErrors();
        }
        $this->assertSame([1, 1], [Approval::count(), Attachment::count()]);
        Storage::disk('local')->assertExists(Attachment::sole()->path);
    }

    /** All versions stay, each with what was said to it, and also in the table for Excel. */
    public function test_every_version_keeps_its_answer(): void
    {
        $this->represent('customer');
        $item = $this->line('14', '100');
        $first = $this->sendToCustomer($this->askCustomer($item, '100', ['agreed_price' => '25'], who: 'manager'));
        $this->customerSays($first, 'refused', ['comment' => 'Rəngi tünddür'])->assertSessionHasNoErrors();
        $this->travelTo('2027-01-08 15:45');
        $second = $this->sendToCustomer($this->askAgain($first, ['model' => 'X-300'], 'manager'));
        $this->customerSays($second)->assertSessionHasNoErrors();
        foreach ([[$first, 'Rədd edilib', 'Rəngi tünddür', $second], [$second, 'Təsdiqlənib: Kafel, Marazzi X-300', '08.01.2027', $first]] as [$version, $answer, $more, $other]) {
            $this->switchTo('buyer')->get(route('approvals.show', $version->id))->assertOk()->assertSee($answer)->assertSee($more)->assertSee(route('approvals.show', $other->id), false);
            $this->switchTo('customer')->get($this->cabinet($version))->assertOk()->assertSee($answer)->assertSee($this->cabinet($other), false);
        }
        $this->switchTo('buyer')->get(route('approvals.show', $first->id))->assertSee('Bu, köhnə versiyadır.');
        $this->get(route('approvals', $this->project->id))->assertSee('№ 1, versiya 2. Kafel, Marazzi X-300')->assertDontSee('X-200');

        $rows = function (string $who): array {
            file_put_contents($path = $this->tempFile(), $this->switchTo($who)->get(route('approvals.excel', $this->project->id))->assertOk()->streamedContent());

            return array_map(fn (array $row) => array_map(fn ($cell) => is_numeric($cell) ? (string) (float) $cell : $cell, $row), IOFactory::load($path)->getActiveSheet()->toArray(formatData: true));
        };
        [$head, $one, $two] = $rows('manager');
        $this->assertSame(['№', 'Versiya', 'Vəziyyət', 'Material', 'Bina', 'Miqdar', 'Vahid', 'Məhsul', 'Marka', 'Model'], array_slice($head, 0, 10));
        $this->assertSame(['1', '1', 'Rədd edilib', 'B01-014 Dam örtüyü', 'B01', '100', 'm²', 'Kafel', 'Marazzi', 'X-200'], array_slice($one, 0, 10));
        $this->assertSame(['1', '2', 'Təsdiqlənib', 'X-300', '25', 'bəli', 'Rauf Əliyev', '08.01.2027 15:45'], [$two[0], $two[1], $two[2], $two[9], $two[13], $two[14], $two[19], $two[20]]);
        $this->assertSame('Rəngi tünddür', $one[21]);
        $this->assertSame([null, null], array_column(array_slice($rows('buyer'), 1), 13), 'no agreed price for the buyer');
    }

    public function test_the_answer_may_come_on_paper(): void
    {
        $approval = $this->sendToCustomer($this->askCustomer($item = $this->line('14', '100')));
        $send = fn (array $form) => $this->switchTo('manager')->post(route('approvals.paper', $approval->id), ['answer' => 'approved', 'decided_name' => 'Nigar Quliyeva, memar', 'decided_on' => '2027-01-04', 'files' => [$this->upload('imza.pdf', "%PDF-1.4\n%imza")], ...$form]);
        $send(['files' => []])->assertSessionHasErrorsIn('kagiz', ['files' => 'Sifarişçinin imzaladığı sənədi əlavə edin.']);
        $send(['decided_name' => ''])->assertSessionHasErrorsIn('kagiz', ['decided_name' => 'Sənədi kim imzalayıb? Yazın.']);
        $send(['decided_on' => '2027-01-06'])->assertSessionHasErrorsIn('kagiz', ['decided_on' => 'Bu tarix hələ gəlməyib.']);
        $send(['answer' => 'refused'])->assertSessionHasErrorsIn('kagiz', ['comment' => 'Sifarişçi nəyi istəmir və ya nəyi dəyişmək istəyir? Yazın.']);
        $this->assertSame('sent', $approval->refresh()->status);
        $send([])->assertSessionHasNoErrors()->assertSessionHas('success', 'Sifarişçinin qərarı yazıldı.');
        $send([])->assertSessionHas('warning', 'Bu qərar artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame([1, 'approved', 'Nigar Quliyeva, memar', '2027-01-04'], [Attachment::count(), $approval->refresh()->answer, $approval->decided_name, $approval->decided_on->format('Y-m-d')]);
        $this->get(route('approvals.show', $approval->id))->assertSee('Nigar Quliyeva, memar')->assertSee('Sistemə yazıb: Elvin Məmmədov')->assertSee('imza.pdf');
        // The customer sees the own paper, and who has signed it.
        $file = Attachment::sole();
        $this->switchTo('customer')->get($this->cabinet($approval))->assertSee('Nigar Quliyeva, memar')->assertSee('İmzalanmış sənəd 1')->assertDontSee('Elvin Məmmədov yazıb');
        $this->get(route('files.show', $file->id))->assertOk();
        $this->ordered($item, '100');
    }

    // ---- files

    public function test_files_are_checked_by_what_is_in_them(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $bag = "variant{$approval->options->sole()->id}";
        $this->attach($approval, [$this->upload('kafel.jpg', '<script>alert(1)</script>')])->assertSessionHasErrorsIn($bag, 'files.0');
        $this->attach($approval, [])->assertSessionHasErrorsIn($bag, 'files');
        $this->attach($approval, [$this->picture('a.jpg'), $this->upload('pasport.pdf', "%PDF-1.4\n%p")])->assertSessionHasNoErrors()->assertSessionHas('success', '2 fayl əlavə edildi.');
        [$photo, $paper] = Attachment::orderBy('mime', 'desc')->get()->all();
        $this->assertSame(['image/jpeg', 'Kafel, Marazzi X-200.jpg', 'pasport.pdf'], [$photo->mime, $photo->original_name, $paper->original_name]);
        $this->delete(route('approvals.detach', [$approval->id, $paper->id]))->assertSessionHasNoErrors();
        $this->delete(route('approvals.detach', [$approval->id, $paper->id]))->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($paper->path);
        // Nobody deletes a file of something else through this address.
        Attachment::keep($this->upload('m.pdf', "%PDF-1.4\n%m"), $this->project, $this->people['director']);
        $other = Attachment::where('attachable_type', 'project')->sole();
        $this->switchTo('manager')->delete(route('approvals.detach', [$approval->id, $other->id]))->assertRedirect();
        $this->assertNotNull($other->fresh());
        // A draft is seen only by those who prepare it, and so are its files.
        foreach (['foreman', 'storekeeper', 'finance', 'customer'] as $who) {
            $this->switchTo($who)->get(route('files.show', $photo->id))->assertNotFound();
        }
        $this->switchTo('buyer')->get(route('files.show', $photo->id))->assertOk();
    }

    public function test_no_more_files_and_products_than_fit(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $papers = fn (int $from, int $count) => array_map(fn (int $number) => $this->upload("s{$number}.pdf", "%PDF-1.4\n%{$number}"), range($from, $from + $count - 1));
        $this->attach($approval, $papers(1, ApprovalOption::FILES))->assertSessionHasNoErrors();
        $this->attach($approval, $papers(50, 1))->assertSessionHasErrorsIn("variant{$approval->options->sole()->id}", 'files');
        foreach (range(2, Approval::OPTIONS) as $number) {
            $this->post(route('approvals.option', $approval->id), ['brand' => "M{$number}", 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $this->post(route('approvals.option', $approval->id), ['brand' => 'x', 'form_key' => $this->key()])->assertSessionHasErrors(['project' => 'Bir sorğuda ən çox 5 variant ola bilər.']);
        $drop = fn (ApprovalOption $option) => $this->delete(route('approvals.option.edit', [$approval->id, $option->id]), ['version' => $this->versionOf(route('approvals.show', $approval->id))]);
        foreach ($approval->options()->get()->slice(1) as $option) {
            $drop($option)->assertSessionHasNoErrors();
        }
        $drop($approval->options->first())->assertSessionHasErrors(['project' => 'Sorğuda ən azı bir məhsul qalmalıdır. Onu dəyişmək üçün “Düzəliş et” düyməsini basın.']);
        $this->assertSame(1, $approval->options()->count());
    }

    // ---- time

    /** Seven days before, three, one, on the day itself, and every day after it. */
    public function test_the_representative_and_the_manager_are_reminded(): void
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100'), '100', ['decide_by' => '2027-01-15']));
        $told = function (string $day): array {
            $this->travelTo("{$day} 09:00");
            Notice::query()->update(['read_at' => now()]);
            foreach (['manager', 'customer'] as $who) {
                $this->switchTo($who)->get(route('home'));
            }

            return $this->unread();
        };
        $both = ['customer' => ['approval_ask'], 'manager' => ['approval_due']];
        foreach (['2027-01-06' => [], '2027-01-08' => $both, '2027-01-09' => [], '2027-01-12' => $both, '2027-01-13' => [], '2027-01-14' => $both, '2027-01-15' => $both, '2027-01-16' => $both, '2027-01-17' => $both] as $day => $expected) {
            $this->assertSame($expected, $told($day), $day);
        }
        $text = fn (string $type) => Notice::where('type', $type)->latest('id')->first()->data['text'];
        $this->assertStringContainsString('Kafel, Marazzi X-200: qərarınız 15.01.2027 tarixinə qədər lazım idi', $text('approval_ask'));
        $this->assertStringContainsString('son tarix 15.01.2027 keçib, hələ baxmayıb. Nümayəndə: Rauf Əliyev +994 50 111 22 33', $text('approval_due'));
        $this->get(route('notices'))->assertOk()->assertSee('Materialı təsdiqləyin');
        $this->get(route('notices.open', Notice::where('type', 'approval_ask')->latest('id')->first()->id))->assertRedirect($this->cabinet($approval));
        $this->switchTo('director')->get(route('control'))->assertSee('Sifarişçidən gecikən cavablar')->assertSee('2 gün gecikir');
        $this->get(route('panel.show', [$this->project->id, 'gecikme']))->assertSee('Sifarişçi cavab verməli idi: 15.01.2027');

        // The answer ends it.
        $this->customerSays($approval)->assertSessionHasNoErrors();
        Notice::where('type', 'approval_answer')->update(['read_at' => now()]);
        $this->assertSame([], $this->unread());
        $this->assertSame([], $told('2027-01-18'));
        $this->switchTo('director')->get(route('control'))->assertDontSee('Sifarişçidən gecikən cavablar');
    }

    /** The bell of the customer has only what is asked of the customer. */
    public function test_the_customer_has_a_bell_of_the_own(): void
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        Notices::tell('task', 'task:1', $this->project, [$this->people['customer']], 'Daxili tapşırıq');
        $page = $this->switchTo('customer')->get(route('notices'))->assertOk()->assertSee('Kafel, Marazzi X-200')->assertDontSee('Daxili tapşırıq');
        $this->assertStringContainsString('class="bell"', $page->getContent());
        $this->assertSame(1, Notices::unread($this->people['customer']));
        $this->get($this->cabinet($approval));
        $this->assertSame(0, Notices::unread($this->people['customer']));
    }

    public function test_a_closed_project_asks_nothing(): void
    {
        $this->represent('customer');
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $draft = $this->askCustomer($this->line('15', '100'));
        $this->project->update(['status' => 'closed']);
        $this->customerSays($approval)->assertRedirect(route('cabinet.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        $this->get($this->cabinet($approval))->assertOk()->assertDontSee('Təsdiq edirəm');
        foreach (['send' => $draft, 'cancel' => $approval, 'renew' => $approval, 'check' => $draft] as $action => $one) {
            $this->switchTo('manager')->post(route("approvals.{$action}", $one->id), ['reason' => 'x'])->assertRedirect(route('projects.show', $this->project->id))->assertSessionHas('warning', Project::CLOSED);
        }
        $this->get(route('approvals.show', $approval->id))->assertOk()->assertDontSee('Cavabı kağız üzərində almışam');
        $this->get(route('approvals.show', $draft->id))->assertOk()->assertDontSee('Sifarişçiyə göndər<', false);
        $this->assertSame(['sent', 'draft'], [$approval->refresh()->status, $draft->refresh()->status]);
    }

    /** What the customer has been asked about does not vanish from the estimate without a word. */
    public function test_a_line_with_a_question_is_not_deleted_from_the_estimate(): void
    {
        $item = $this->line('14', '100');
        $approval = $this->askCustomer($item);
        $this->assertSame([$item->id => ['təsdiq sorğusu']], Estimates::operations([$item->id]));
        $this->sendToCustomer($approval);
        $this->switchTo('manager')->post(route('approvals.cancel', $approval->id), ['reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame([], Estimates::operations([$item->id]));
    }

    public function test_the_page_for_paper(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'), '100', ['agreed_price' => '25', 'colour' => 'Bej'], who: 'manager');
        $this->attach($approval, [$this->upload('Vitra_18_AZN.pdf', "%PDF-1.4\n%x")], who: 'manager');
        $page = $this->get(route('approvals.print', $approval->id))->assertOk();
        foreach (['Materialın təsdiqi, sorğu № 1', 'Məktəb', 'Marazzi', 'Bej', '100 m²', '1 m² üçün 25,00 AZN', 'Sənəd 1, PDF', 'Təsdiq edirəm', 'İmza'] as $text) {
            $page->assertSee($text);
        }
        $page->assertDontSee('Vitra')->assertDontSee('href="'.route('approvals', $this->project->id), false);
    }

    /** A material that only this question has brought in goes away with it, and one that was asked for stays. */
    public function test_a_deleted_draft_takes_its_own_material_along(): void
    {
        $item = $this->line('14', '100');
        $about = ['movqe' => '', 'esas' => 'yox', 'name' => 'Lampa', 'unit' => 'ədəd', 'site_id' => $item->site_id, 'extra_reason' => 'Dəhliz üçün', 'product' => ''];
        $this->switchTo('buyer')->post(route('approvals.create', $this->project->id), [...$this->approvalForm($item, '12'), ...$about])->assertSessionHasNoErrors();
        $extra = ExtraMaterial::sole();
        $approval = Approval::sole();
        $this->assertSame('Lampa, Marazzi X-200', $approval->name());
        // For the others it does not exist yet: it stands only in a draft.
        $this->switchTo('foreman')->get(route('stock.item', [$this->project->id, $extra->ref()]))->assertNotFound();
        $this->switchTo('buyer')->post(route('requests.create', $this->project->id), $form = $this->requestForm($extra, '12'))->assertSessionHasNoErrors();
        $this->post(route('requests.send', MaterialRequestLine::where('form_key', $form['form_key'])->sole()->request_id))->assertSessionHasNoErrors();
        $this->dropQuestion($approval)->assertSessionHasNoErrors();
        $this->assertNotNull($extra->fresh());
    }

    /** Many questions are one page of fifty, and as many queries as for three. */
    public function test_a_long_list_costs_no_more_than_a_short_one(): void
    {
        $this->represent('customer');
        $count = function (string $who, string $url): int {
            $this->switchTo($who)->get($url)->assertOk();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->get($url)->assertOk();

            return tap(count(DB::getQueryLog()), fn () => DB::disableQueryLog());
        };
        $urls = [['buyer', route('approvals', $this->project->id)], ['customer', route('cabinet.approvals', $this->project->id)], ['customer', route('cabinet.show', $this->project->id)], ['manager', route('projects.show', $this->project->id)], ['director', route('control')]];
        foreach (range(1, 3) as $number) {
            $this->sendToCustomer($this->askCustomer($this->line((string) $number, '100')));
        }
        $few = array_map(fn (array $page) => $count(...$page), $urls);
        foreach (range(4, 12) as $number) {
            $this->sendToCustomer($this->askCustomer($this->line((string) $number, '100')));
        }
        $this->assertSame($few, array_map(fn (array $page) => $count(...$page), $urls));
    }
}
