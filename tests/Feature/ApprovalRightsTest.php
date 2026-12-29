<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalOption;
use App\Models\EstimateLine;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 16: the pages of a question open for everybody who needs them and show what this person may see, and an old page undoes nothing that somebody else has done. */
class ApprovalRightsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-05 10:00');
        $this->buildProject();
        $this->represent('customer');
    }

    private function cabinet(Approval $approval): string
    {
        return route('cabinet.approval', [$approval->project_id, $approval->id]);
    }

    /** @return array{Approval, EstimateLine, EstimateLine} the same tiles for two buildings, 100 m² and 40 m² */
    private function forTwoBuildings(): array
    {
        [$item, $other] = [$this->line('14', '100'), $this->line('3', '40', 'B02')];

        return [$this->askCustomer($item, '100', ['lines' => [$other->ref() => ['on' => '1', 'quantity' => '40']]]), $item, $other];
    }

    /** One more product to choose from. */
    private function another(Approval $approval, string $brand): ApprovalOption
    {
        $this->switchTo('buyer')->post(route('approvals.option', $approval->id), ['product' => 'Kafel', 'brand' => $brand, 'form_key' => $this->key()])->assertSessionHas('success');

        return $approval->options()->get()->last();
    }

    private function attach(ApprovalOption $option, array $files): TestResponse
    {
        return $this->switchTo('buyer')->post(route('approvals.attach', [$option->approval_id, $option->id]), ['files' => $files]);
    }

    /** Whoever has been told that something has changed looks at that very page and presses once more: what its form sends along. */
    private function markOn(TestResponse $page): ?string
    {
        preg_match('/name="version" value="(\w+)"/', $page->getContent(), $found);

        return $found[1] ?? null;
    }

    /** @return list<array{string, ?string}> the products of a question as they are kept */
    private function products(Approval $approval): array
    {
        return $approval->options()->get()->map(fn (ApprovalOption $option) => [$option->brand, $option->model])->all();
    }

    // ---- the pages open

    /** Pipes are called "Boru 1/2". The photo of such a product opens for the staff and for the customer, and the browser can save it. */
    public function test_a_photo_opens_whatever_the_product_is_called(): void
    {
        foreach (['14' => 'Boru 1/2', '15' => 'Boru 1\2'] as $seq => $name) {
            $approval = $this->askCustomer($this->line((string) $seq, '100'), more: ['product' => $name]);
            $this->attach($approval->options->first(), [$this->picture()])->assertSessionHas('success');
            $photo = $approval->options()->sole()->attachments()->sole();
            $this->sendToCustomer($approval);
            foreach (['buyer' => 'Boru 1-2, Marazzi X-200.jpg', 'customer' => "foto-{$photo->id}.jpg"] as $who => $file) {
                $this->switchTo($who)->get(route('files.tile', $photo->id))->assertOk();
                $this->assertStringContainsString($file, $this->get(route('files.show', $photo->id))->assertOk()->headers->get('content-disposition'));
            }
        }
    }

    /** The same tiles go into two buildings, and the customer chooses between two products. Such a question is changed, gets its files and is deleted like any other. */
    public function test_two_products_for_two_buildings_and_their_files(): void
    {
        [$approval] = $this->forTwoBuildings();
        $this->get(route('approvals.option', $approval->id))->assertOk()->assertSee('Başqa variant təklif et');
        [$first, $second] = [$approval->options->first(), $this->another($approval, 'Vitra')];
        $edit = route('approvals.option.edit', [$approval->id, $second->id]);
        $this->put($edit, ['version' => $this->versionOf($edit), 'product' => 'Kafel', 'brand' => 'Vitra', 'model' => 'V-2'])->assertSessionHas('success', 'Saxlanıldı.');
        $this->assertSame([['Marazzi', 'X-200'], ['Vitra', 'V-2']], $this->products($approval));
        $this->attach($second, [$this->picture(), $this->upload('pasport.pdf', self::PDF)])->assertSessionHas('success', '2 fayl əlavə edildi.');
        $this->attach($first, [$this->picture()])->assertSessionHas('success', 'Fayl əlavə edildi.');
        $this->assertSame([1, 2], [$first->attachments()->count(), $second->attachments()->count()]);
        $this->dropQuestion($approval)->assertSessionHas('success', 'Qaralama silindi.');
        $this->assertModelMissing($approval);
    }

    /** The van has brought the tiles for the second building too, which nobody has ordered. The storekeeper sees at each of the two lines what the customer has chosen. */
    public function test_goods_for_two_buildings_are_compared_with_one_agreement(): void
    {
        [$approval, $item, $other] = $this->forTwoBuildings();
        $this->another($approval, 'Vitra');
        $this->sendToCustomer($approval);
        $this->customerSays($approval, 'approved', ['option' => $approval->options()->first()->id])->assertSessionHasNoErrors();
        $receipt = $this->startReceipt($this->ordered($item, '60'));
        $this->post(route('receipts.line', $receipt->id), ['movqe' => $other->ref(), 'quantity' => '40', 'form_key' => $this->key()])->assertSessionHas('success', 'Material əlavə edildi.');
        $page = $this->get(route('receipts.show', $receipt->id))->assertOk()->assertSee('Qəbulu təsdiqlə')->getContent();
        $this->assertSame(2, substr_count($page, 'Sifarişçinin təsdiqlədiyi: Kafel, Marazzi X-200'));
    }

    /** Whatever a made-up form sends, a position stands in the question once, with the quantity that was written first. */
    public function test_a_position_that_is_sent_twice_stands_there_once(): void
    {
        [$item, $other] = [$this->line('14', '100'), $this->line('3', '40', 'B02')];
        $lines = array_map(fn (string $quantity) => ['on' => '1', 'quantity' => $quantity], [$item->ref() => '5', $other->ref() => '40', "0{$other->ref()}" => '7']);
        $approval = $this->askCustomer($item, '100', ['lines' => $lines]);
        $this->assertSame([[$item->id, '100.0000'], [$other->id, '40.0000']], $approval->items()->get()->map(fn (ApprovalItem $row) => [$row->estimate_line_id, $row->quantity])->all());
    }

    /** Six files are chosen and the button is pressed twice. All of them are there already, and that is no mistake: only what is new has to fit into ten. */
    public function test_a_second_press_with_many_files_is_no_mistake(): void
    {
        $option = $this->askCustomer($this->line('14', '100'))->options->first();
        $papers = fn (int $from, int $to) => array_map(fn (int $number) => $this->upload("s{$number}.pdf", self::PDF.$number), range($from, $to));
        $this->attach($option, [$this->picture(), ...$papers(1, 5)])->assertSessionHas('success', '6 fayl əlavə edildi.');
        $this->attach($option, [$this->picture(), ...$papers(1, 5)])->assertSessionHasNoErrors()->assertSessionHas('warning', 'Bu fayl artıq əlavə edilib.');
        $this->attach($option, $papers(4, 7))->assertSessionHas('success', '2 fayl əlavə edildi.');
        $this->attach($option, $papers(6, 10))->assertSessionHasErrorsIn("variant{$option->id}", ['files' => 'Bir məhsulda ən çox 10 fayl ola bilər. İndi 8 fayl var.']);
        $this->assertSame(8, $option->attachments()->count());
    }

    // ---- the page is older than the question

    /** The manager takes back a question that nobody has answered. If the customer has agreed in the meantime, the agreement must not be cancelled by somebody who has not seen it. */
    public function test_an_answer_that_came_meanwhile_is_not_cancelled_unseen(): void
    {
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        $page = route('approvals.show', $approval->id);
        $cancel = fn (?string $seen) => $this->switchTo('manager')->from($page)->followingRedirects()->post(route('approvals.cancel', $approval->id), ['version' => $seen, 'reason' => 'Cavab gəlmir']);
        $seen = $this->versionOf($page);
        $this->customerSays($approval)->assertSessionHasNoErrors();
        $told = $cancel($seen)->assertSee('Bu arada sifarişçi cavab verib: Təsdiqlənib. Yuxarıda qərara baxın, lazımdırsa, yenidən basın.')->assertSee('value="Cavab gəlmir"', false);
        $this->assertSame('approved', $approval->refresh()->status);
        // Now it has been seen.
        $cancel($mark = $this->markOn($told))->assertSee('Sorğu ləğv edildi. O, tarixçədə qalır.');
        $this->assertSame('cancelled', $approval->refresh()->status);
        // A colleague had the same page: the form is gone, and the refusal is seen all the same.
        $cancel($mark)->assertSee('Bunu ləğv etmək olmur, vəziyyəti: Ləğv edilib.');
    }

    /** Several people prepare one question. What one of them has written is neither overwritten nor deleted from a page that another one opened before: that page tells of it first, and does it when the button is pressed again. */
    public function test_an_old_page_of_a_draft_takes_nothing_away(): void
    {
        $approval = $this->askCustomer($item = $this->line('14', '100'));
        $second = $this->another($approval, 'Vitra');
        [$page, $edit, $product] = [route('approvals.show', $approval->id), route('approvals.edit', $approval->id), route('approvals.option.edit', [$approval->id, $second->id])];
        foreach ([
            [$edit, 'put', $edit, $this->approvalForm($item, '90', ['brand' => 'Kale']), 'Bu arada başqa əməkdaş sorğunu dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.', 'value="Kale"', 'Saxlanıldı.'],
            [$product, 'put', $product, ['product' => 'Kafel', 'brand' => 'Vitra', 'model' => 'V-9'], 'Siz yazarkən başqa əməkdaş bu məlumatı dəyişib.', 'value="V-9"', 'Saxlanıldı.'],
            [$page, 'delete', route('approvals.drop', [$this->project->id, $approval->id]), [], 'Bu arada başqa əməkdaş sorğunu dəyişib. Yoxlayın, sonra silin.', 'V-2', 'Qaralama silindi.'],
        ] as $at => [$from, $method, $url, $form, $told, $kept, $done]) {
            $press = fn (?string $seen) => $this->switchTo('buyer')->from($from)->followingRedirects()->{$method}($url, [...$form, 'version' => $seen]);
            $seen = $this->switchTo('buyer')->versionOf($from);
            $this->switchTo('manager')->put($product, ['version' => $this->versionOf($product), 'product' => 'Kafel', 'brand' => 'Vitra', 'model' => "V-{$at}"])->assertSessionHas('success', 'Saxlanıldı.');
            $refused = $press($seen)->assertSee($told)->assertSee($kept, false);
            $this->assertSame([[$at === 0 ? 'Marazzi' : 'Kale', 'X-200'], ['Vitra', "V-{$at}"]], $this->products($approval));
            $press($this->markOn($refused))->assertSee($done);
        }
        $this->assertModelMissing($approval);
    }

    /** A colleague has sent the question and the customer has refused it, while the manager still had the button. The page must not say that it was sent now. */
    public function test_what_is_over_already_is_not_called_sent(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $page = route('approvals.show', $approval->id);
        $seen = $this->switchTo('manager')->versionOf($page);
        $send = fn () => $this->switchTo('manager')->from($page)->followingRedirects()->post(route('approvals.send', $approval->id), ['version' => $seen]);
        $this->sendToCustomer($approval, 'director');
        $send()->assertSee('Sifarişçiyə göndərildi.');
        $this->customerSays($approval, 'refused', ['comment' => 'Rəngi olmaz'])->assertSessionHasNoErrors();
        $send()->assertSee('Sorğunun vəziyyəti: Rədd edilib. Onu indi göndərmək olmaz.')->assertDontSee('Sifarişçiyə göndərildi.');
        $this->assertSame(['refused', $this->people['director']->id], [$approval->refresh()->status, $approval->sent_by]);
    }

    /** The customer has agreed to the first product, goes back and chooses the second one. The first answer stays and the page says which one that is: only the very same answer is a second press. */
    public function test_another_answer_is_told_what_is_recorded(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $second = $this->another($approval, 'Vitra')->id;
        $this->sendToCustomer($approval);
        $first = ['option' => $approval->options()->first()->id, 'comment' => 'Bej'];
        $say = fn (array $form) => $this->switchTo('customer')->from($this->cabinet($approval))->followingRedirects()->post($this->cabinet($approval), ['answer' => 'approved', ...$form]);
        $say($first)->assertSee('Qərarınız qeyd olundu: təsdiqlənib.');
        $say($first)->assertSee('Qərarınız artıq qeyd olunub.');
        foreach ([[...$first, 'option' => $second], [...$first, 'comment' => 'Boz']] as $other) {
            $say($other)->assertSee('Bu sorğuya artıq cavab verilib. Təsdiqlənib: Kafel, Marazzi X-200. Səhvdirsə, şirkətə xəbər verin.')->assertDontSee('Qərarınız artıq qeyd olunub.');
        }
        $this->assertSame([[true, false], 'Bej'], [$approval->options()->pluck('is_chosen')->all(), $approval->refresh()->comment]);
    }

    /** The same if the answer was written down from a paper: neither another paper nor the buttons that the representative still had on the page change it. */
    public function test_an_answer_from_a_paper_is_not_replaced(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $second = $this->another($approval, 'Vitra')->id;
        $this->sendToCustomer($approval);
        $paper = ['answer' => 'approved', 'option' => $approval->options()->first()->id, 'decided_name' => 'Rauf Əliyev', 'decided_on' => '2027-01-04'];
        $write = fn (array $more = []) => $this->switchTo('manager')->from(route('approvals.show', $approval->id))->followingRedirects()->post(route('approvals.paper', $approval->id), [...$paper, 'files' => [$this->upload('imza.pdf', self::PDF)], ...$more]);
        $write()->assertSee('Sifarişçinin qərarı yazıldı.');
        $recorded = 'Bu sorğuya artıq cavab verilib. Təsdiqlənib: Kafel, Marazzi X-200.';
        foreach ([['option' => $second], ['decided_name' => 'Nigar Quliyeva'], ['decided_on' => '2027-01-05']] as $other) {
            $write($other)->assertSee("{$recorded} Səhvdirsə, onu ləğv edin və yeni versiya hazırlayın.");
        }
        $this->customerSays($approval, 'refused', ['comment' => 'Yox'])->assertSessionHasErrors(['project' => "{$recorded} Səhvdirsə, şirkətə xəbər verin."]);
        $this->assertSame(['approved', 'Rauf Əliyev', '2027-01-04', null, 1], [$approval->refresh()->status, $approval->decided_name, $approval->decided_on->format('Y-m-d'), $approval->comment, $approval->attachments()->count()]);
        $this->assertSame([true, false], $approval->options()->pluck('is_chosen')->all());
    }

    // ---- who sees and may do what

    /** As long as the buyer may order by an agreement, its page has the button that cancels it, whatever has become of the newer version. By an agreement that was replaced nobody orders, and there is nothing to cancel. */
    public function test_an_agreement_in_force_can_be_cancelled_from_its_page(): void
    {
        [$former] = $this->forTwoBuildings();
        $this->customerSays($this->sendToCustomer($former))->assertSessionHasNoErrors();
        $next = fn (array $more = []) => $this->sendToCustomer($this->askAgain($former, ['brand' => 'Vitra', ...$more]));
        $this->customerSays($approval = $next())->assertSessionHasNoErrors();
        $button = fn (Approval $of) => str_contains($this->switchTo('manager')->get(route('approvals.show', $of->id))->assertOk()->getContent(), 'action="'.route('approvals.cancel', $of->id).'"');
        $this->assertSame([false, true], [$button($former), $button($approval)]);

        $this->customerSays($next(), 'refused', ['comment' => 'Rəngi olmaz'])->assertSessionHasNoErrors();
        $this->assertTrue($button($approval), 'the newer version was refused');
        $this->switchTo('manager')->post(route('approvals.cancel', $next()->id), ['reason' => 'Lazım deyil'])->assertSessionHasNoErrors();
        $this->assertTrue($button($approval), 'the newer version was taken back');
        // The newest agreement is about the first building alone, and this one goes on for the second.
        $this->customerSays($next(['lines' => []]))->assertSessionHasNoErrors();
        $this->assertTrue($button($approval), 'the newer version is about one of two buildings');
        $this->post(route('approvals.cancel', $approval->id), ['version' => $this->versionOf(route('approvals.show', $approval->id)), 'reason' => 'Bu məhsul buraxılmır'])->assertSessionHas('success');
        $this->assertSame(['cancelled', 'Bu məhsul buraxılmır'], [$approval->refresh()->status, $approval->cancel_reason]);
    }

    /** Somebody of the staff also stands for the customer. The page of the customer shows such a person the agreed price only if the work in the company does. */
    public function test_a_person_with_two_roles_sees_the_agreed_price_by_own_right(): void
    {
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100'), more: ['agreed_price' => '431,57'], who: 'manager'));
        $sees = [];
        foreach ([Role::Buyer, Role::Foreman, Role::Storekeeper, Role::Manager, Role::Finance] as $role) {
            $person = $this->person("{$role->value}2", [$role, Role::Customer]);
            $person->memberProjects()->attach($this->project);
            $sees[$role->value] = str_contains($this->said($this->switchTo($person)->get($this->cabinet($approval))->assertOk()), '1 m² üçün 431,57 AZN');
        }
        $this->assertSame(['buyer' => false, 'foreman' => false, 'storekeeper' => false, 'manager' => true, 'finance' => true], $sees);
    }

    /** The paper names the contract only for those who may open it. The others print the same paper without it. */
    public function test_the_contract_stands_on_the_paper_for_those_who_see_contracts(): void
    {
        $approval = $this->askCustomer($this->line('14', '100'));
        $this->switchTo('manager')->post(route('contracts.create', $this->project->id), $this->contractForm(['number' => 'ZQ-77/2027']))->assertSessionHasNoErrors();
        $this->sendToCustomer($approval);
        foreach (['director' => true, 'manager' => true, 'estimator' => true, 'buyer' => false, 'foreman' => false, 'storekeeper' => false] as $who => $sees) {
            $page = $this->said($this->switchTo($who)->get(route('approvals.print', $approval->id))->assertOk()->assertSee('Sifarişçinin qərarı'));
            $this->assertSame($sees, str_contains($page, 'Müqavilə № ZQ-77/2027, 05.01.2027'), $who);
        }
    }

    /** Whoever is taken out of the project and comes back later does not answer for the customer again by itself: the manager has to say so. */
    public function test_the_right_to_answer_goes_with_the_project(): void
    {
        [$rauf, $here, $other] = [$this->people['customer'], $this->project, $this->makeProject('Bağça')];
        $save = fn (array $had, array $has) => $this->switchTo('admin')->put(route('users.update', $rauf->id), ['full_name' => 'Rauf', 'username' => 'customer', 'roles' => ['customer'], 'is_active' => '1', 'had' => implode(',', array_column($had, 'id')), 'projects' => array_column($has, 'id')])->assertSessionHas('success');
        $may = fn () => array_map(fn ($project) => $rauf->fresh()->mayApprove($project), [$here, $other]);
        $save([$here], [$here, $other]);
        $this->assertSame([true, false], $may());
        $save([$here, $other], [$other]);
        $this->assertSame([false, false], $may());
        $save([$other], [$here, $other]);
        $this->assertSame([false, false], $may());
    }

    /** What does not fit is described in one box. Too long a text is refused there and stays as it was typed: cut in silence, it would lose its end, and a posted receipt does not change any more. */
    public function test_a_long_description_of_the_difference_is_refused_and_not_cut(): void
    {
        $this->agreed($item = $this->line('14', '100'));
        $receipt = $this->startReceipt($this->ordered($item, '50'));
        $line = $receipt->lines()->sole();
        $page = route('receipts.show', $receipt->id);
        $post = fn (string $text) => $this->from($page)->followingRedirects()->post(route('receipts.save', $receipt->id), ['action' => 'post', 'lines' => [$line->id => ['quantity' => '50', 'fits' => '0', 'misfit' => $text]]]);
        $text = str_repeat('ə', 300);
        $box = $post("{$text}!")->assertSee('Ən çox 300 simvol ola bilər.')->getContent();
        $this->assertMatchesRegularExpression("/<input(?=[^>]* value=\"{$text}!\")[^>]* maxlength=\"300\"/", $box);
        $this->assertNull($receipt->refresh()->posted_at);
        $post($text)->assertSee('Qəbul təsdiqləndi.');
        $this->assertSame([false, $text], [$line->refresh()->fits, $line->misfit]);
    }

    // ---- a closed project

    /** Nothing goes on in a closed project. No page of it asks for an answer, promises one or has a button for it, and the representative reads why. */
    public function test_a_closed_project_waits_for_no_answer(): void
    {
        [$asked, $checked, $draft] = array_map(fn (string $seq) => $this->askCustomer($this->line($seq, '100')), ['14', '15', '16']);
        $this->post(route('approvals.check', $checked->id))->assertSessionHasNoErrors();
        $this->sendToCustomer($asked);
        $id = $this->project->id;
        $pages = [
            ['customer', $this->cabinet($asked), ['Cavabınız 12.01.2027 tarixinə qədər lazımdır.', 'Qərarınız', 'Rədd edirəm']],
            ['customer', route('cabinet.approvals', $id), ['Cavabınız gözlənilir']],
            ['customer', route('cabinet.show', $id), ['Sizdən cavab gözlənilir']],
            ['buyer', route('approvals', $id), ['Yeni sorğu']],
            ['buyer', route('approvals.show', $draft->id), ['Fayl əlavə et', 'Başqa variant təklif et', 'Yoxlamaya ver', 'Düzəliş et', 'Qaralamanı sil']],
            ['buyer', route('approvals.show', $checked->id), ['Layihə rəhbəri yoxlayır.']],
            ['manager', route('approvals.show', $checked->id), ['Sifarişçiyə göndər', 'Düzəlişə qaytar']],
            ['manager', route('approvals.show', $asked->id), ['Cavabı kağız üzərində almışam', 'Sorğunu geri götür']],
            ['manager', route('approvals.rules', $id), ['Yadda saxla', 'Mövqe əlavə et']],
            ['manager', route('projects.show', $id), ['1 sorğu cavab gözləyir']],
        ];
        $found = function () use ($pages): array {
            foreach ($pages as [$who, $url, $words]) {
                $page = $this->said($this->switchTo($who)->get($url)->assertOk());
                $found[] = [$who, $url, array_values(array_filter($words, fn (string $word) => str_contains($page, $word)))];
            }

            return $found;
        };
        $this->assertSame($pages, $found());
        $this->project->update(['status' => 'closed']);
        $this->assertSame(array_map(fn (array $page) => [$page[0], $page[1], []], $pages), $found());
        $this->switchTo('customer')->get($this->cabinet($asked))->assertSee('Layihə bağlanıb, cavab lazım deyil.')->assertDontSee('Bu layihədə materialları siz təsdiq etmirsiniz');
    }
}
