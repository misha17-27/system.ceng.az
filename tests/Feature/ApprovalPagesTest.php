<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Attachment;
use App\Models\Notice;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\BuildsProject;
use Tests\TestCase;

/** Step 16: what the pages, the paper and the Excel file say about a question to the customer. Everybody has to read there what is meant, whether it still holds and what to do next. */
class ApprovalPagesTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-05 10:00');
        $this->buildProject();
    }

    /** What this person reads there. */
    private function page(string $route, mixed $parameters, string $who = 'manager'): string
    {
        return $this->said($this->switchTo($who)->get(route($route, $parameters))->assertOk());
    }

    /** @param list<string> $texts */
    private function assertSays(array $texts, string $page): void
    {
        foreach ($texts as $text) {
            $this->assertStringContainsString($text, $page);
        }
    }

    /** @return list<array<int, mixed>> the rows of the Excel file as the manager gets it, without the names of the columns */
    private function table(): array
    {
        file_put_contents($path = $this->tempFile(), $this->switchTo('manager')->get(route('approvals.excel', $this->project->id))->assertOk()->streamedContent());

        return array_slice(IOFactory::load($path)->getActiveSheet()->toArray(), 1);
    }

    /** @return array<string, string> for every box of this page a text as long as the box says */
    private function full(string $url): array
    {
        preg_match_all('/<(?:input|textarea) id="(\w+)"[^>]* maxlength="(\d+)"/', $this->get($url)->assertOk()->getContent(), $boxes);

        return array_combine($boxes[1], array_map(fn (string $name, string $length) => mb_substr(str_repeat("{$name}ə", 1000), 0, (int) $length), $boxes[1], $boxes[2]));
    }

    private function cancel(Approval $approval): void
    {
        $this->switchTo('manager')->post(route('approvals.cancel', $approval->id), ['reason' => 'Fikrimizi dəyişdik'])->assertSessionHasNoErrors();
        $this->assertSame('cancelled', $approval->refresh()->status);
    }

    // ---- the products

    /** The products of one question often have one name. Whoever has to describe the empty one is told which of them it is, as the page calls them. */
    public function test_the_message_says_which_product_is_empty(): void
    {
        $approval = $this->askCustomer($item = $this->line('14', '100'), '100', ['product' => 'Döşəmə kafeli']);
        foreach (['Vitra', ''] as $brand) {
            $this->post(route('approvals.option', $approval->id), ['product' => 'Döşəmə kafeli', 'brand' => $brand, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $this->assertSays(['Döşəmə kafeli Bizim təklifimiz', 'Döşəmə kafeli Variant 3'], $this->page('approvals.show', $approval->id, 'buyer'));
        $empty = '“Döşəmə kafeli”: hansı məhsul olduğu bilinmir. Markasını, modelini və ya texniki göstəricilərini yazın, ya da foto əlavə edin.';
        $this->post(route('approvals.check', $approval->id))->assertSessionHasErrors(['project' => "Variant 3, {$empty}"]);
        $this->put($url = route('approvals.edit', $approval->id), [...$this->approvalForm($item, '100', ['product' => 'Döşəmə kafeli', 'brand' => '', 'model' => '']), 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->post(route('approvals.check', $approval->id))->assertSessionHasErrors(['project' => "Bizim təklifimiz, {$empty}"]);
        $this->assertSame('draft', $approval->refresh()->status);
    }

    /** An empty name becomes that of the material, as the page promises, and not that of another product: the customer would agree to something that nobody sells. */
    public function test_a_product_without_a_name_is_called_as_the_material(): void
    {
        $approval = $this->askCustomer($this->line('14', '100', more: ['name' => 'Döşəmə kafeli']), '100', ['product' => 'Marazzi Classic']);
        $this->get($url = route('approvals.option', $approval->id))->assertSee('Yazmasanız, materialın adı götürüləcək.');
        $this->post($url, ['product' => '', 'brand' => 'Kale', 'model' => 'K-7', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $option = $approval->options()->get()->last();
        $this->assertSame('Döşəmə kafeli, Kale K-7', $option->label());
        foreach (['Kale Basic' => 'Kale Basic, Kale K-8', '' => 'Döşəmə kafeli, Kale K-8'] as $typed => $label) {
            $this->put($url = route('approvals.option.edit', [$approval->id, $option->id]), ['product' => $typed, 'brand' => 'Kale', 'model' => 'K-8', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
            $this->assertSame($label, $option->refresh()->label());
        }
    }

    /** Two variants may differ in nothing but the colour or the size. Wherever one of them is named they are told apart, or the wrong one is written down and bought. */
    public function test_variants_are_told_apart_by_colour_and_size(): void
    {
        $approval = $this->askCustomer($item = $this->line('14', '100'), '100', ['colour' => 'Bej', 'size' => '60 × 60 sm']);
        foreach (['60 × 60 sm', '30 × 30 sm'] as $size) {
            $this->post(route('approvals.option', $approval->id), ['product' => 'Kafel', 'brand' => 'Marazzi', 'model' => 'X-200', 'colour' => 'Boz', 'size' => $size, 'form_key' => $this->key()])->assertSessionHasNoErrors();
        }
        $this->sendToCustomer($approval);
        // The paper names them by number and the customer writes the number, so the form for the signed paper has it too.
        $this->assertSays(['Variant 3: Kafel'], $this->page('approvals.print', $approval->id));
        $this->assertSays(['Variant 1: Kafel, Marazzi X-200, Bej, 60 × 60 sm Variant 2: Kafel, Marazzi X-200, Boz, 60 × 60 sm Variant 3: Kafel, Marazzi X-200, Boz, 30 × 30 sm'], $this->page('approvals.show', $approval->id));
        $this->post(route('approvals.paper', $approval->id), [
            'answer' => 'approved', 'option' => $approval->options()->get()->last()->id, 'decided_name' => 'Nigar Quliyeva', 'decided_on' => '2027-01-05', 'files' => [$this->upload('imza.pdf', self::PDF)],
        ])->assertSessionHasNoErrors();
        $chosen = 'Kafel, Marazzi X-200, Boz, 30 × 30 sm';
        $this->assertStringEndsWith("Təsdiqlənib: {$chosen}", Notice::where('type', 'approval_answer')->where('notifiable_id', $this->people['buyer']->id)->sole()->data['text']);
        $this->decided($item, '60');
        $this->assertSays(["Təsdiqlənib: {$chosen}"], $this->page('orders.create', $this->project->id, 'buyer'));
        $this->assertSays(["№ 1. {$chosen}"], $this->page('approvals', $this->project->id, 'foreman'));
        $this->assertSays([$chosen], $this->page('cabinet.approvals', $this->project->id, 'customer'));
    }

    // ---- the form

    /** A mistake is told in the words of its box: a day that has passed is not today, and the quantity is that of one position and not of the whole project. */
    public function test_a_mistake_is_told_in_the_words_of_its_box(): void
    {
        $item = $this->line('14', '100');
        $wrong = ['quantity' => '', 'decide_by' => '2027-01-04'];
        $said = ['quantity' => 'Bu mövqe üçün cəmi nə qədər lazımdır? Yazın.', 'decide_by' => 'Bu tarix keçib. Bugünkü və ya sonrakı tarixi seçin, sifarişçiyə vaxt qalsın.'];
        $this->switchTo('buyer')->post(route('approvals.create', $this->project->id), [...$this->approvalForm($item, '100'), ...$wrong])->assertSessionHasErrors($said);
        $this->assertSame(0, Approval::count());
        // Today is not too late.
        $approval = $this->askCustomer($item, '100', ['decide_by' => '2027-01-05']);
        $this->put(route('approvals.edit', $approval->id), [...$this->approvalForm($item, '100'), ...$wrong])->assertSessionHasErrors($said);
    }

    /** The program itself proposes what happens if the answer is late. That can be saved as it stands, however long the title of the work is, and the customer reads one sentence with one full stop. */
    public function test_the_effect_that_the_program_proposes_fits_into_its_box(): void
    {
        $item = $this->line('14', '100');
        $this->inForce($item, '100', '2027-03-01', '2027-03-10', ['title' => $title = mb_substr(str_repeat('Döşəmənin hazırlanması və kafel döşənməsi ', 8), 0, 300)]);
        $page = $this->switchTo('buyer')->get(route('approvals.create', [$this->project->id, 'movqe' => $item->ref()]))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<input id="effect"[^>]* value="([^"]+)"/', $page, $box));
        $effect = html_entity_decode($box[1], ENT_QUOTES);
        $this->assertStringStartsWith('“'.mb_substr($title, 0, 150), $effect);
        $this->assertStringEndsWith('” işi: material 01.03.2027 tarixinə sahədə olmalıdır', $effect);
        $approval = $this->askCustomer($item, '100', ['effect' => $effect]);
        $this->assertSame($effect, $approval->effect);

        $typed = $this->askCustomer($this->line('15', '100'), '100', ['effect' => 'Döşəmə işləri dayanacaq.']);
        foreach ([[$approval, $effect], [$typed, 'Döşəmə işləri dayanacaq']] as [$question, $sentence]) {
            $this->sendToCustomer($question);
            $this->assertMatchesRegularExpression('/ Gecikərsə: '.preg_quote($sentence, '/').'\.(?!\.)/u', $this->page('cabinet.approval', [$this->project->id, $question->id], 'customer'));
        }
    }

    /** Every box says how much it takes. So much goes all the way, to the customer, onto the paper and into the table, and one letter more is refused at its box. */
    public function test_a_box_takes_as_much_as_it_says(): void
    {
        $more = fn (array $texts): array => array_map(fn (string $text) => "{$text}a", $texts);
        $item = $this->line('14', '100', more: ['name' => str_repeat('ə', 300)]);
        $texts = $this->switchTo('buyer')->full($create = route('approvals.create', [$this->project->id, 'movqe' => $item->ref()]));
        $this->assertSame(['product', 'brand', 'model', 'colour', 'size', 'spec', 'effect', 'note'], array_keys($texts));
        $this->post($create, $this->approvalForm($item, '100', $more($texts)))->assertSessionHasErrors(array_keys($texts));
        $approval = $this->askCustomer($item, '100', $texts);
        // A photo is called as the product.
        $this->post(route('approvals.attach', [$approval->id, $approval->options->sole()->id]), ['files' => [$this->picture()]])->assertSessionHasNoErrors();
        $this->assertLessThanOrEqual(200, mb_strlen(Attachment::sole()->original_name));
        $this->sendToCustomer($approval);
        $this->assertSays(array_values($texts), $this->page('cabinet.approval', [$this->project->id, $approval->id], 'customer'));

        $said = $this->switchTo('manager')->full(route('approvals.show', $approval->id));
        $this->assertSame(['decided_name', 'comment'], array_keys($said));
        $write = fn (array $said) => $this->post(route('approvals.paper', $approval->id), ['answer' => 'changes', 'decided_on' => '2027-01-05', 'files' => [$this->upload('imza.pdf', self::PDF)], ...$said]);
        $write($more($said))->assertSessionHasErrorsIn('kagiz', array_keys($said));
        $write($said)->assertSessionHasNoErrors();
        foreach (['approvals.show', 'approvals.print'] as $route) {
            $this->assertSays(array_values([...$texts, ...$said]), $this->page($route, $approval->id, 'buyer'));
        }
        $this->assertSays(["{$texts['product']}, {$texts['brand']} {$texts['model']}, {$texts['colour']}, {$texts['size']}", $said['comment']], $this->page('journal', [], 'director'));
        $this->assertSame([], array_diff([...array_diff_key($texts, ['effect' => '', 'note' => '']), "{$said['decided_name']} (kağız üzərində)", $said['comment']], $this->table()[0]));
    }

    /** Whoever cannot open an account for the customer is told who can, and does not look for a page that they do not have. */
    public function test_the_manager_is_told_who_can_make_an_account_for_the_customer(): void
    {
        $this->project->members()->detach($this->people['customer']->id);
        foreach (['manager' => false, 'director' => true] as $who => $can) {
            $page = $this->switchTo($who)->get(route('approvals.rules', $this->project->id))->assertOk()->assertSee('Bu layihəyə sifarişçinin hesabı bağlanmayıb.')->getContent();
            $this->assertSame([$can, ! $can], [str_contains($page, 'href="'.route('users.create').'"'), str_contains($page, 'Hesabı şirkət rəhbəri və ya administrator yarada bilər: ona deyin.')], $who);
            $this->get(route('users.create'))->assertStatus($can ? 200 : 403);
        }
    }

    // ---- what holds

    /** What the customer has agreed to is in force until they agree to something else. The page of that version says so and how much may still be bought, and one that was replaced does not look as if nothing had been agreed to. */
    public function test_a_former_version_says_whether_it_still_holds(): void
    {
        [$holds, $old] = ['Yeni versiya var, amma bu təsdiq hələ qüvvədədir.', 'Bu, köhnə versiyadır.'];
        $first = $this->agreed($this->line('14', '100'), '100');
        $second = $this->sendToCustomer($this->askAgain($first, ['model' => 'X-300']));
        $this->customerSays($second, 'refused', ['comment' => 'Rəngi tünddür'])->assertSessionHasNoErrors();
        $page = $this->page('approvals.show', $first->id, 'buyer');
        $this->assertSays([$holds, 'Təsdiqlənib 100 m²', 'Almaq olar 100 m²'], $page);
        $this->assertStringNotContainsString($old, $page);

        $third = $this->sendToCustomer($this->askAgain($second, ['model' => 'X-400']));
        $this->customerSays($third)->assertSessionHasNoErrors();
        $page = $this->page('approvals.show', $first->id, 'buyer');
        $this->assertSays([$old, 'Təsdiqlənib: Kafel, Marazzi X-200'], $page);
        foreach ([$holds, 'Təsdiqlənib 0 m²', 'Almaq olar'] as $text) {
            $this->assertStringNotContainsString($text, $page);
        }
    }

    /** An agreement that was cancelled is no agreement: the list asks for a new question although no rule demands one, and wherever the material is bought it says that it was cancelled, not that nobody has asked. */
    public function test_a_cancelled_agreement_has_to_be_asked_for_again(): void
    {
        $item = $this->line('14', '100');
        $approval = $this->agreed($item, '100');
        $line = $this->decided($item, '60');
        $this->assertStringNotContainsString('Sorğu hazırlanmalıdır', $this->page('approvals', $this->project->id, 'buyer'));
        $this->cancel($approval);
        $this->switchTo('buyer')->get(route('approvals', $this->project->id))->assertSee('Sorğu hazırlanmalıdır')->assertSee(route('approvals.create', [$this->project->id, 'movqe' => $item->ref()]));
        foreach ([route('orders.create', $this->project->id), route('requests.show', $line->request_id), route('purchases'), route('stock.item', [$this->project->id, $item->ref()])] as $url) {
            $this->get($url)->assertOk()->assertSee('Sorğu ləğv edilib')->assertDontSee('Sorğu göndərilməyib');
        }
    }

    /** What was said to a question stays with it when it is cancelled: the paper and the table for Excel have both. The customer reads what fits the own answer, for only an agreement was ever in force. */
    public function test_a_cancelled_question_keeps_its_answer(): void
    {
        $this->represent('customer');
        $rows = [];
        foreach ([
            'approved' => ['Təsdiqlənib', 'Bu qərar daha qüvvədə deyil: şirkət sorğunu ləğv edib.'], 'refused' => ['Rədd edilib', 'Şirkət bu sorğunu ləğv edib.'],
            'changes' => ['Düzəliş tələb olunur', 'Şirkət bu sorğunu ləğv edib.'], '' => ['', 'Bu sorğu geri götürülüb, cavab lazım deyil.'],
        ] as $answer => [$name, $told]) {
            $approval = $this->sendToCustomer($this->askCustomer($this->line((string) (count($rows) + 1), '100')));
            if ($answer) {
                $this->customerSays($approval, $answer, ['comment' => '=1+1'])->assertSessionHasNoErrors();
            }
            $this->cancel($approval);
            $this->assertSays(array_filter([$name, $told]), $page = $this->page('cabinet.approval', [$this->project->id, $approval->id], 'customer'));
            $this->assertSame($answer === 'approved', str_contains($page, 'qüvvədə deyil'));
            // Nobody signs any more what was taken back.
            $paper = $this->page('approvals.print', $approval->id);
            $this->assertSays(array_filter(['Ləğv edilib: bu sorğu artıq qüvvədə deyil.', $name]), $paper);
            $this->assertStringNotContainsString('İmza', $paper);
            $rows[] = $answer ? ["Ləğv edilib, cavab: {$name}", '=1+1'] : ['Ləğv edilib', null];
        }
        // What the customer writes is a text there, whatever it begins with.
        $this->assertSame($rows, array_map(fn (array $row) => [$row[2], $row[21]], $this->table()));
    }

    // ---- the paper

    /** The paper goes out to be signed. It says how much of the quantity is another product that was bought before, and whoever prints it too early is told that it may still change and that no signed answer can be entered yet. */
    public function test_the_paper_says_what_was_bought_and_that_it_was_not_sent_yet(): void
    {
        $item = $this->line('14', '100');
        $this->ordered($item, '30');
        $approval = $this->askCustomer($item, '100');
        $inside = 'Bu sorğu hələ göndərilməyib və dəyişə bilər. İmzalanmış cavab sistemə yalnız sorğu sifarişçiyə göndəriləndən sonra yazılır.';
        $bought = 'Bu yerlər üçün artıq 30 m² alınıb və ya yoldadır. Bu məhsuldan alınacaq: 70 m².';
        $this->assertSays([$inside, $bought], $this->page('approvals.print', $approval->id));
        $this->sendToCustomer($approval);
        foreach ([['approvals.print', $approval->id, 'manager'], ['approvals.show', $approval->id, 'manager'], ['cabinet.approval', [$this->project->id, $approval->id], 'customer']] as [$route, $parameters, $who]) {
            $page = $this->page($route, $parameters, $who);
            $this->assertSays([$bought], $page);
            $this->assertStringNotContainsString($inside, $page);
        }
    }

    /** The agreed price is signed together with the rest. Whoever may not see it prints a paper without it, and is told that it is missing and who prints the whole one. */
    public function test_a_paper_without_the_agreed_price_says_so(): void
    {
        $priced = $this->sendToCustomer($this->askCustomer($this->line('14', '100'), '100', ['agreed_price' => '25'], who: 'manager'));
        $plain = $this->sendToCustomer($this->askCustomer($this->line('15', '100')));
        $missing = 'Bu sorğuda sifarişçi ilə razılaşdırılan qiymət var. Siz onu görmürsünüz və bu vərəqdə də yoxdur. İmza üçün vərəqi layihə rəhbəri çap etməlidir.';
        foreach (['director' => true, 'manager' => true, 'estimator' => true, 'buyer' => false, 'foreman' => false, 'storekeeper' => false] as $who => $sees) {
            $page = $this->page('approvals.print', $priced->id, $who);
            $this->assertSame([$sees, ! $sees], [str_contains($page, '1 m² üçün 25,00 AZN'), str_contains($page, $missing)], $who);
            $this->assertStringNotContainsString($missing, $this->page('approvals.print', $plain->id, $who));
        }
    }

    /** A new estimate may leave out what the customer was asked about, and the staff has to see that before they buy. The paper and the page of the customer do not say it: the estimate is the company's own affair. */
    public function test_a_position_that_has_left_the_estimate_is_marked_for_the_staff(): void
    {
        [$roof, $door] = [$this->line('14', '100'), $this->line('15', '40', 'B02', ['name' => 'Qapı'])];
        $approval = $this->sendToCustomer($this->askCustomer($roof, '100', ['lines' => [$door->ref() => ['on' => '1', 'quantity' => '40']]]));
        $door->forceFill(['removed_in' => 2])->save();
        $page = $this->page('approvals.show', $approval->id, 'buyer');
        $this->assertSays(['B02-015 Qapı smetadan çıxarılıb'], $page);
        $this->assertSame(1, substr_count($page, 'smetadan çıxarılıb'));
        foreach ([$this->page('approvals.print', $approval->id), $this->page('cabinet.approval', [$this->project->id, $approval->id]), $this->page('cabinet.approval', [$this->project->id, $approval->id], 'customer')] as $page) {
            $this->assertSays(['B02-015 Qapı'], $page);
            $this->assertStringNotContainsString('smetadan çıxarılıb', $page);
        }
    }

    // ---- the way to it

    /** Two lists stand on the page, one below the other. The next page of either opens at that list and leaves the other one where it was, or both have to be looked for again. */
    public function test_the_next_page_of_a_list_opens_at_that_list(): void
    {
        $this->demandApproval();
        $line = $this->ask($this->line('1', '100'), '5');
        foreach (range(2, 21) as $seq) {
            $line->replicate()->forceFill(['estimate_line_id' => $this->line((string) $seq, '100')->id, 'form_key' => $this->key()])->save();
        }
        $asked = $this->askCustomer($this->line('101', '100'), '100', ['product' => 'Kafel 1.']);
        foreach (range(2, 51) as $number) {
            $copy = $asked->replicate()->forceFill(['number' => $number, 'form_key' => $this->key()]);
            $copy->save();
            $copy->options()->create(['name' => "Kafel {$number}."]);
            $copy->items()->forceCreate(['estimate_line_id' => $this->line((string) (100 + $number), '100')->id, 'site_id' => $line->estimateLine->site_id, 'quantity' => '100']);
        }
        $list = fn (array $more = []): string => route('approvals', [$this->project->id, ...$more]);
        $first = $this->get($list())->assertOk()->assertSee('id="sorgusuz"', false)->assertSee('id="sorgular"', false);
        $first->assertSee($list(['sorgusuz' => 2]).'#sorgusuz')->assertSee($list(['sehife' => 2]).'#sorgular')->assertSee('B01-020')->assertDontSee('B01-021')->assertSee('Kafel 2.')->assertDontSee('Kafel 1.');
        $this->get($list(['sorgusuz' => 2]))->assertSee('B01-021')->assertDontSee('B01-020')->assertSee('Kafel 2.')->assertSee($list(['sorgusuz' => 2, 'sehife' => 2]).'#sorgular');
        $this->get($list(['sehife' => 2]))->assertSee('B01-020')->assertSee('Kafel 1.')->assertDontSee('Kafel 2.')->assertSee($list(['sehife' => 2, 'sorgusuz' => 2]).'#sorgusuz');
    }

    /** The staff looks at the cabinet with the eyes of the customer. The way back to the own page stands there only for those who may open it: the others would find a refusal behind it. */
    public function test_the_cabinet_leads_back_only_those_who_may_open_the_page(): void
    {
        $this->people['both'] = $this->person('both', [Role::Finance, Role::Customer]);
        $this->project->members()->attach($this->people['both']->id);
        $approval = $this->sendToCustomer($this->askCustomer($this->line('14', '100')));
        foreach (['manager' => true, 'both' => false] as $who => $may) {
            foreach ([['cabinet.approvals', $this->project->id, route('approvals', $this->project->id)], ['cabinet.approval', [$this->project->id, $approval->id], route('approvals.show', $approval->id)]] as [$route, $parameters, $own]) {
                $page = $this->switchTo($who)->get(route($route, $parameters))->assertOk()->assertSee('Sifarişçi bu səhifəni belə görür.')->getContent();
                $this->assertSame($may, str_contains($page, "href=\"{$own}\""), $who);
                $this->get($own)->assertStatus($may ? 200 : 403);
            }
        }
    }

    /** What the customer was asked about a material of the schedule is one press away. If the newest version is about another building only, that is the former one, by which this material is still bought. */
    public function test_the_schedule_leads_to_the_question_about_its_material(): void
    {
        [$one, $two, $three] = [$this->line('14', '100'), $this->line('14', '50', 'B02'), $this->line('20', '10', more: ['name' => 'Boya'])];
        $first = $this->agreed($one, '100', ['lines' => [$two->ref() => ['on' => '1', 'quantity' => '50']]]);
        $this->customerSays($this->sendToCustomer($this->askAgain($first, ['model' => 'X-300', 'lines' => []])))->assertSessionHasNoErrors();
        $this->demandApproval();
        foreach ([$two, $three] as $item) {
            $this->inForce($item, '10', '2027-03-15', '2027-03-20', ['delivery_days' => '5']);
        }
        preg_match_all('/<a href="([^"]+)">(Sorğuya bax|Sorğu hazırla)</u', $this->switchTo('buyer')->get(route('schedule', [$this->project->id, 'gorunus' => 'materiallar']))->assertOk()->getContent(), $links);
        $this->assertSame([[route('approvals.show', $first->id), route('approvals.create', [$this->project->id, 'movqe' => $three->ref()])], ['Sorğuya bax', 'Sorğu hazırla']], [$links[1], $links[2]]);
    }

    /** One agreement may be about two buildings. Neither line of the order is more than what is left, only both together are: without their sum nobody finds the mistake. */
    public function test_an_order_is_told_how_much_its_lines_take_together(): void
    {
        [$first, $second] = [$this->line('14', '150'), $this->line('3', '40', 'B02')];
        $this->agreed($first, '135.5', ['lines' => [$second->ref() => ['on' => '1', 'quantity' => '40']]]);
        [$one, $two] = [$this->decided($first, '150'), $this->decided($second, '40')];
        $said = 'Sifarişçi cəmi 175,5 m² təsdiqləyib, ondan 175,5 m² qalıb. Bu sifarişdə cəmi 190 m² yazılıb. Çox lazımdırsa, təsdiqin yeni versiyasını hazırlayın.';
        $this->switchTo('buyer')->post(route('orders.store', $this->project->id), $this->orderForm([[$one, '150', '10'], [$two, '40', '10']]))->assertSessionHasErrors(["lines.{$one->id}.quantity" => $said, "lines.{$two->id}.quantity" => $said]);
    }
}
