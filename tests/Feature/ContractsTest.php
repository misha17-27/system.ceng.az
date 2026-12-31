<?php

namespace Tests\Feature;

use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\Change;
use App\Models\Contract;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\Tender;
use App\Support\Estimate\Totals;
use App\Support\Role;
use App\Support\Tender\Contracts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\BuildsProject;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** The signed contract. With it a tender becomes a project, and what was agreed becomes the estimate. */
class ContractsTest extends TestCase
{
    use BuildsProject, MakesWorkbook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function sign(Project $project, array $more = []): TestResponse
    {
        return $this->switchTo('manager')->from(route('contracts.create', $project->id))->post(route('contracts.create', $project->id), $this->contractForm($more));
    }

    public function test_a_state_tender_from_the_customers_file_to_the_contract(): void
    {
        $customer = Customer::create(['name' => 'Təhsil Nazirliyi', 'sector' => 'state', 'voen' => '1234567890', 'address' => 'Bakı', 'contact' => 'Elçin Həsənov']);
        $this->switchTo('manager')->post(route('tenders.create'), $this->tenderForm(['name' => 'Məktəb təmiri', 'customer_id' => $customer->id, 'number' => 'DT-118', 'representative' => 'Aygün Quliyeva']))->assertSessionHasNoErrors();
        $tender = Tender::sole()->project;

        // The estimate comes without sale prices. The file is kept byte for byte.
        $file = $this->workbook([
            [14, 'B01', 'Dam işləri', 'Dam örtüyü', 'Profil 0,5 mm', 'İş və material', 'm²', 100, null, 12, 5],
            [15, 'B01', 'Dam işləri', 'Taxta', null, 'Material', 'm³', '8,5', 520, 430, 0],
        ], 'S-7');
        $bytes = file_get_contents($file->getRealPath());
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('estimator')->post(route('estimates.upload', $tender->id), ['file' => $file])->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        $this->get(route('estimates.preview', $draft->id))->assertOk()->assertSee('1 mövqenin satış qiyməti hələ yoxdur')->assertSee('yazılmayıb');
        $this->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasNoErrors();
        $estimate = $tender->estimates()->sole();
        $this->get(route('estimates.show', $estimate->id))->assertOk()->assertSee('1 mövqenin satış qiyməti hələ yoxdur')->assertSee('qiymət yoxdur');

        // Two versions; the customer takes the second one.
        $line = $estimate->lines()->where('seq', '14')->sole()->id;
        $price = function (string $price) use ($tender, $line) {
            $offer = $this->draftOffer($tender, null);
            $this->post(route('offers.save', $offer->id), [...$this->priceForm($offer, [$line => $price]), 'action' => 'send'])->assertSessionHasNoErrors();
            $this->approveOffer($offer)->assertSessionHasNoErrors();

            return $offer->refresh();
        };
        [$first, $second] = [$price('24'), $price('22')];
        $this->assertSame(['6820.00', '6620.00'], [$first->amount, $second->amount]);
        $this->accept($tender, $second);
        $this->get(route('tenders.show', $tender->id))->assertSee('Qəbul edilib: 23.12.2026')->assertSee('versiya 2, '.azn('6620').' AZN')->assertSee(route('contracts.create', $tender->id));

        // The form knows the sum, the customer and the manager.
        $this->get(route('contracts.create', $tender->id))->assertOk()->assertSee('Sifarişçinin qəbul etdiyi təklif (versiya 2)')->assertSee('value="6620"', false)
            ->assertSee('value="Təhsil Nazirliyi"', false)->assertSee('value="1234567890"', false)->assertSee('value="Aygün Quliyeva"', false)->assertSee('<option value="'.$this->people['manager']->id.'" selected>', false);
        $this->sign($tender, ['amount' => '6 620,00', 'customer_name' => 'Təhsil Nazirliyi', 'file' => $this->upload('Müqavilə.pdf', "%PDF-1.4\nimza")])->assertRedirect(route('contracts.show', $tender->id))->assertSessionHas('success');

        $tender->refresh();
        $this->assertSame(['L-002', 'preparing', '2026-12-23', '2027-06-23'], [$tender->code, $tender->status, $tender->starts_on->format('Y-m-d'), $tender->ends_on->format('Y-m-d')]);
        $contract = $tender->contract;
        $this->assertSame([$second->id, '6620.00', '6620.00', null, '5355.00', 0], [$contract->offer_id, $contract->amount, $contract->estimate_amount, $contract->difference_reason, $contract->budget, $contract->unpriced]);
        $this->get(route('home'))->assertSee('Məktəb təmiri');
        $this->get(route('tenders'))->assertDontSee('Məktəb təmiri');
        $this->get(route('tenders', ['hal' => 'arxiv']))->assertSee('Məktəb təmiri')->assertSee('Müqavilə № M-15, 23.12.2026');
        $this->get(route('projects.show', $tender->id))->assertOk()->assertSee('Müqavilə № M-15')->assertSee(azn('6620').' AZN')->assertSee('Tender və qiymət təklifləri');
        $this->get(route('contracts.show', $tender->id))->assertOk()->assertSee('Müqavilə.pdf')->assertDontSee('faylı hələ əlavə edilməyib')->assertDontSee('Fərq:');

        // The estimate of the contract has the agreed prices, and the first one still opens as it was.
        $estimate->refresh();
        $this->assertSame([2, 'contract', ['22.0000', '520.0000']], [$estimate->version, $estimate->origin, $estimate->lines()->pluck('sale_price')->all()]);
        $this->assertSame([[1, 'file']], $estimate->versions()->get()->map(fn ($version) => [$version->version, $version->origin])->all());
        $this->switchTo('estimator')->get(route('estimates.show', $estimate->id))->assertSee('Versiya 2, müqavilə smetası')->assertSee('Versiya 1, ilkin smeta')->assertDontSee('yazılmayıb');
        $this->get(route('estimates.version', [$estimate->id, 1]))->assertOk()->assertSee('Bu, əvvəlki smetadır: Versiya 1, ilkin smeta')->assertSee('yazılmayıb')->assertSee('B01-014')->assertSee('100 m²');
        $this->get(route('estimates.version', [$estimate->id, 2]))->assertNotFound();
        $this->assertSame($bytes, $this->get(route('estimates.file', $estimate->id))->assertOk()->streamedContent());
        // Both versions of the offer stay too, and none of them can be changed.
        $this->get(route('offers.show', $first->id))->assertOk()->assertSee(azn('6820'));
        $this->assertSame([], $this->pricesShownIn($this->get(route('offers.print', $second->id))));
    }

    /** @return array<string> */
    private function pricesShownIn(TestResponse $page): array
    {
        return array_values(array_filter(['12,00', '430,00', '17,00', '5,00 ', '1 700', '5 355', 'maya', 'mənfəət'], fn (string $secret) => str_contains(str_replace("\u{00A0}", ' ', $page->getContent()), $secret)));
    }

    public function test_a_contract_for_another_sum_needs_a_reason(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->accept($tender);
        // Accepted for 2 200, signed for 2 100.
        $this->sign($tender, ['amount' => '2100'])->assertSessionHasErrors(['difference_reason' => 'Qəbul edilən təklif '.azn('2200').' AZN-dir. Müqavilə ondan '.azn('100').' AZN azdır. Fərqin səbəbini yazın.']);
        $this->assertSame([0, 'tender', '22.0000', 1], [Contract::count(), $tender->refresh()->status, $this->salePrice($tender) ?? '22.0000', $tender->estimates()->sole()->version]);
        $this->sign($tender, ['amount' => '2100', 'difference_reason' => 'Sifarişçiyə güzəşt'])->assertSessionHasNoErrors();
        $contract = Contract::sole();
        $this->assertSame(['2100.00', '2200.00', '-100.00'], [$contract->amount, $contract->estimate_amount, (string) $contract->difference()]);
        $this->get(route('contracts.show', $tender->id))->assertSee('Qəbul edilən təklif: '.azn('2200').' AZN. Fərq: -100,00 AZN.')->assertSee('Səbəb: Sifarişçiyə güzəşt');
        // The estimate keeps the prices of the offer: the discount is on the whole.
        $this->assertSame('22.0000', $this->salePrice($tender));
    }

    private function salePrice(Project $project): ?string
    {
        return $project->estimates()->first()->lines()->first()->sale_price;
    }

    public function test_the_customers_card_changes_and_the_contract_does_not(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->accept($tender);
        $customer = $tender->customer;
        $customer->update(['voen' => '1111111111', 'address' => 'Gəncə', 'contact' => 'Rauf']);
        $this->get(route('contracts.create', $tender->id))->assertSee('value="1111111111"', false)->assertSee('value="Gəncə"', false)->assertSee('value="Rauf"', false);
        $this->sign($tender, ['customer_voen' => '1111111111', 'customer_address' => 'Gəncə', 'representative' => 'Rauf'])->assertSessionHasNoErrors();
        $customer->update(['name' => 'Yeni ad MMC', 'voen' => '2222222222', 'address' => 'Şəki', 'contact' => 'Samir']);
        $this->get(route('contracts.show', $tender->id))->assertSee('Sifarişçi MMC, VÖEN 1111111111, Gəncə')->assertSee('Rauf')->assertDontSee('2222222222')->assertDontSee('Yeni ad MMC');
    }

    public function test_a_project_without_a_tender_gets_its_contract_directly(): void
    {
        $this->line('1', '100');
        $this->line('2', '3', more: ['purchase_price' => null]);
        $this->switchTo('manager')->get(route('contracts.create', $this->project->id))->assertOk()->assertSee('Layihənin smetaları')->assertSee('value="2266"', false);
        $this->sign($this->project)->assertSessionHasErrors(['difference_reason' => 'Smetaların cəmi '.azn('2266').' AZN-dir. Müqavilə ondan '.azn('66').' AZN azdır. Fərqin səbəbini yazın.']);
        $this->project->update(['starts_on' => '2026-11-01']);
        $this->sign($this->project, ['amount' => '2300', 'difference_reason' => 'Əlavə iş'])->assertSessionHasNoErrors();
        $contract = Contract::sole();
        // Whatever cannot be counted is left out of the plan, and it is said how many lines that is.
        $this->assertSame([null, '1700.00', 1, '34.00'], [$contract->offer_id, $contract->budget, $contract->unpriced, (string) $contract->difference()]);
        $this->assertSame(['active', '2026-11-01', '2027-06-23', 1], [$this->project->refresh()->status, $this->project->starts_on->format('Y-m-d'), $this->project->ends_on->format('Y-m-d'), $this->project->estimates()->sole()->version]);
        $this->switchTo('director')->get(route('contracts.show', $this->project->id))->assertSee(azn('1700').' AZN')->assertSee('1 mövqenin alış və ya işçilik qiyməti məlum deyildi')->assertDontSee('Tender və qiymət təklifləri');

        // With no estimate at all there is nothing to compare with.
        $empty = $this->makeProject('Boş');
        $empty->members()->attach($this->people['manager']);
        $this->switchTo('manager')->get(route('contracts.create', $empty->id))->assertOk()->assertDontSee('Məbləğ fərqlidirsə');
        $this->sign($empty, ['number' => 'M-16', 'amount' => '500'])->assertSessionHasNoErrors();
        $this->assertSame([null, '0.00', null], [$empty->contract->estimate_amount, $empty->contract->budget, $empty->contract->difference()]);
    }

    public function test_the_manager_who_writes_the_contract_stands_in_it_already(): void
    {
        $this->people['second'] = $this->person('zaur', [Role::Manager]);
        $this->project->members()->attach($this->people['second']);
        foreach (['manager' => 'manager', 'second' => 'second', 'director' => 'manager'] as $who => $chosen) {
            $this->assertSame($this->people[$chosen]->id, $this->switchTo($who)->get(route('contracts.create', $this->project->id))->assertOk()->viewData('contract')->manager_id, $who);
        }
    }

    public function test_a_project_has_one_contract_however_often_the_button_is_pressed(): void
    {
        $this->line('1', '100');
        $form = $this->contractForm();
        $url = route('contracts.create', $this->project->id);
        $this->switchTo('manager')->post($url, $form)->assertSessionHas('success');
        $this->post($url, $form)->assertRedirect(route('contracts.show', $this->project->id))->assertSessionHas('warning', 'Bu layihənin müqaviləsi artıq yazılıb.');
        $this->post($url, $this->contractForm(['number' => 'X']))->assertSessionHas('warning');
        $this->get($url)->assertRedirect(route('contracts.show', $this->project->id));
        $this->assertSame(['M-15'], Contract::pluck('number')->all());
    }

    public function test_two_presses_on_their_way_at_once_make_one_contract(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->accept($tender);
        $form = $this->contractForm();
        $url = route('contracts.create', $tender->id);
        $this->meanwhile(fn () => app(Contracts::class)->sign(Project::find($tender->id), $this->people['manager'], $this->contractForm(['form_key' => $form['form_key']]), null));
        $this->post($url, $form)->assertRedirect(route('contracts.show', $tender->id))->assertSessionHas('warning', 'Bu müqavilə artıq yazılıb, təkrar yazılmadı.');
        $this->assertSame([1, 2, 1], [Contract::count(), $tender->estimates()->sole()->version, $tender->estimates()->sole()->versions()->count()]);
    }

    public function test_somebody_elses_contract_written_at_the_same_moment_wins(): void
    {
        $this->line('1', '100');
        $this->switchTo('manager');
        $this->meanwhile(fn () => app(Contracts::class)->sign(Project::find($this->project->id), $this->people['director'], $this->contractForm(['number' => 'D-1']), null));
        $this->post(route('contracts.create', $this->project->id), $this->contractForm())->assertSessionHasErrors(['project' => 'Bu layihənin müqaviləsini başqa əməkdaş artıq yazıb.']);
        $this->assertNotContains('M-15', Contract::pluck('number')->all());
    }

    public function test_a_tender_has_no_contract_before_the_customer_agrees(): void
    {
        $tender = $this->tender();
        $url = route('contracts.create', $tender->id);
        $this->switchTo('manager')->get($url)->assertRedirect(route('tenders.show', $tender->id))->assertSessionHas('warning');
        $this->offer($tender);
        $this->switchTo('manager')->post($url, $this->contractForm())->assertRedirect(route('tenders.show', $tender->id));
        $this->assertSame([0, 'tender'], [Contract::count(), $tender->refresh()->status]);
    }

    public function test_what_was_accepted_must_still_be_the_estimate(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->accept($tender);
        $tender->estimates()->sole()->lines()->update(['quantity' => '110']);
        $this->sign($tender)->assertSessionHasErrors(['project' => 'Versiya 1 hazırkı smetaya uyğun deyil. Tenderi yenidən açın və yeni versiya hazırlayın.']);
        $this->assertSame([0, 'tender'], [Contract::count(), $tender->refresh()->status]);
    }

    public function test_dates_and_sums_make_sense(): void
    {
        $this->line('1', '100');
        foreach ([
            'number' => '', 'dated_on' => '2026-12-24', 'amount' => '0', 'vat' => 'x', 'starts_on' => '', 'ends_on' => '2026-12-22', 'advance' => '2200,01', 'retention' => '100', 'customer_name' => '', 'manager_id' => (string) $this->people['foreman']->id,
        ] as $field => $wrong) {
            $this->sign($this->project, [$field => $wrong])->assertSessionHasErrors($field);
        }
        $this->sign($this->project, ['file' => $this->upload('x.pdf', "MZ\x90")])->assertSessionHasErrors('file');
        $this->assertSame(0, Contract::count());
        $this->sign($this->project, ['advance' => '2200', 'retention' => '5,5', 'payment_terms' => "10 gün\nakt üzrə"])->assertSessionHasNoErrors();
        $this->get(route('contracts.show', $this->project->id))->assertSee(azn('2200').' AZN')->assertSee('5,5%')->assertSee('10 gün')->assertSee('İmzalanmış müqavilənin faylı hələ əlavə edilməyib');
    }

    public function test_a_mistake_is_corrected_with_a_reason_and_the_old_words_stay_in_the_journal(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $contract = $this->contract($tender, ['advance' => '500']);
        $second = $this->people['manager2'] = $this->person('manager2', [Role::Manager]);
        $url = route('contracts.edit', $tender->id);
        $form = fn (array $more) => [...$this->contractForm(['advance' => '500', ...$more]), 'version' => $this->versionOf($url)];
        $this->switchTo('manager')->get($url)->assertOk()->assertSee('value="M-15"', false)->assertSee('value="500"', false)->assertSee('Nəyi və niyə düzəldirsiniz?');
        $this->put($url, $form(['number' => 'M-16']))->assertSessionHasErrors(['reason' => 'Nəyi və niyə düzəltdiyinizi yazın.']);
        $this->put($url, $form(['amount' => '2150', 'reason' => 'x']))->assertSessionHasErrors('difference_reason');
        $this->assertSame(['M-15', '2200.00'], [$contract->refresh()->number, $contract->amount]);
        $this->put($url, $form(['number' => 'M-16', 'amount' => '2150', 'difference_reason' => 'Güzəşt', 'manager_id' => $second->id, 'reason' => 'Yazı səhvi']))->assertSessionHasNoErrors();
        $this->assertSame(['M-16', '2150.00', '2200.00', 'Güzəşt', $second->id], [$contract->refresh()->number, $contract->amount, $contract->estimate_amount, $contract->difference_reason, $contract->manager_id]);
        $this->assertSame('Müqavilə № M-16 düzəldildi. Səbəb: Yazı səhvi. Əvvəl: nömrə M-15, məbləğ '.azn('2200').', layihə rəhbəri Manager, fərqin səbəbi yox idi', LogEntry::latest('id')->value('text'));
        // The new manager is in the team now and hears of it. The one before stays in the team.
        $this->assertTrue($tender->members()->whereKey($second->id)->exists() && $tender->members()->whereKey($this->people['manager']->id)->exists());
        $this->assertSame(['contract'], Notice::where('notifiable_id', $second->id)->whereNull('read_at')->pluck('type')->all());

        // An old page does not undo it.
        $old = $this->switchTo('manager')->versionOf($url);
        $this->switchTo('director')->put($url, $form(['number' => 'M-17', 'amount' => '2150', 'difference_reason' => 'Güzəşt', 'manager_id' => $second->id, 'reason' => 'x']))->assertSessionHasNoErrors();
        $this->switchTo('manager')->put($url, [...$form(['number' => 'M-15', 'reason' => 'x']), 'version' => $old])->assertSessionHasErrors('project');
        $this->assertSame('M-17', $contract->refresh()->number);
        // Back at the sum of the offer, the reason for a difference has no meaning any more.
        $this->put($url, $form(['number' => 'M-17', 'difference_reason' => 'Güzəşt', 'manager_id' => $second->id, 'reason' => 'x']))->assertSessionHasNoErrors();
        $this->assertSame(['2200.00', null], [$contract->refresh()->amount, $contract->difference_reason]);
    }

    public function test_corrected_days_reach_the_project_unless_somebody_has_planned_others(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->contract($tender, ['ends_on' => '2026-12-30']);
        $url = route('contracts.edit', $tender->id);
        $correct = fn (array $more) => $this->put($url, [...$this->contractForm($more), 'reason' => 'Səhv gün', 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $days = fn () => array_map(fn (string $day) => $tender->refresh()->$day->format('Y-m-d'), ['starts_on', 'ends_on']);
        $this->switchTo('manager');
        $correct(['ends_on' => '2027-12-30'])->assertSessionHas('success', 'Müqavilə düzəldildi. Layihənin tarixləri də dəyişdi.');
        $this->assertSame(['2026-12-23', '2027-12-30'], $days());
        // The project was to end earlier than the contract says, and that plan stays.
        $tender->update(['ends_on' => '2027-11-01']);
        $correct(['starts_on' => '2027-01-10', 'ends_on' => '2028-01-31'])->assertSessionHas('success', 'Müqavilə düzəldildi. Layihənin tarixləri də dəyişdi.');
        $this->assertSame(['2027-01-10', '2027-11-01'], $days());
        $correct(['number' => 'M-99', 'starts_on' => '2027-01-10', 'ends_on' => '2028-01-31'])->assertSessionHas('success', 'Müqavilə düzəldildi.');
    }

    public function test_the_journal_keeps_every_old_word_however_long_it_is(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $terms = rtrim(str_repeat('Ödəniş akt imzalanandan sonra on iş günü ərzində. ', 16));
        $this->contract($tender, ['payment_terms' => $terms]);
        $reason = rtrim(str_repeat('Səhv yazılmışdı ', 18));
        $url = route('contracts.edit', $tender->id);
        $this->switchTo('manager')->put($url, [...$this->contractForm(['number' => 'M-16', 'amount' => '2150', 'difference_reason' => 'Güzəşt', 'payment_terms' => 'Nağd']), 'reason' => $reason, 'version' => $this->versionOf($url)])->assertSessionHasNoErrors();
        $this->assertSame("Müqavilə № M-16 düzəldildi. Səbəb: {$reason}. Əvvəl: nömrə M-15, məbləğ ".azn('2200').", ödəniş şərtləri {$terms}, fərqin səbəbi yox idi", LogEntry::latest('id')->value('text'));
        $this->switchTo('director')->get(route('journal'))->assertSee($terms);
    }

    public function test_the_hidden_mark_of_a_form_tells_nothing_of_the_costs(): void
    {
        $this->line('1', '100');
        $this->sign($this->project)->assertSessionHasNoErrors();
        $shown = $this->switchTo('manager')->versionOf(route('contracts.edit', $this->project->id));
        // The planned cost is in it. Whoever knows the rest of the form could try all sums one by one, if only the way to count the mark were known.
        $contract = Contract::sole();
        $this->assertSame('1700.00', $contract->budget);
        $this->assertSame(Controller::version($contract), $shown);
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $this->assertNotSame(Controller::version($contract), $shown);
    }

    public function test_the_signed_paper_opens_to_those_who_see_contracts(): void
    {
        $this->line('1', '100');
        $this->sign($this->project)->assertSessionHasNoErrors();
        $attach = route('contracts.attach', $this->project->id);
        $this->post($attach, [])->assertSessionHasErrors(['file' => 'Fayl seçin.']);
        $this->post($attach, ['file' => $this->upload('a.docx', 'x')])->assertSessionHasErrors('file');
        $file = $this->upload('Müqavilə.pdf', "%PDF-1.4\nimza");
        $this->post($attach, ['file' => $file])->assertSessionHas('success', 'Fayl əlavə edildi.');
        $this->post($attach, ['file' => $file])->assertSessionHas('warning', 'Bu fayl artıq əlavə edilib.');
        $paper = Contract::sole()->attachments()->sole();
        [$page, $url] = [route('contracts.show', $this->project->id), route('files.show', $paper->id)];
        foreach (['director' => 200, 'manager' => 200, 'estimator' => 200, 'finance' => 200, 'foreman' => 403, 'buyer' => 403, 'storekeeper' => 403, 'admin' => 403, 'customer' => 403] as $who => $status) {
            $this->assertSame([$status, $status === 200 ? 200 : 404], [$this->switchTo($who)->get($page)->getStatusCode(), $this->get($url)->getStatusCode()], $who);
            $project = $this->get(route('projects.show', $this->project->id))->getContent();
            $this->assertSame($status === 200, str_contains($project, 'Müqavilə № M-15'), $who);
        }
        $this->project->members()->detach($this->people['finance']);
        $this->switchTo('finance')->get($page)->assertNotFound();
        $this->get($url)->assertNotFound();
    }

    public function test_a_wrong_file_of_the_contract_is_taken_away_with_a_reason(): void
    {
        $this->line('1', '100');
        $this->sign($this->project)->assertSessionHasNoErrors();
        $attach = fn (string $name) => $this->switchTo('manager')->post(route('contracts.attach', $this->project->id), ['file' => $this->picture($name)])->assertSessionHas('success');
        $attach('Başqa müqavilə.jpg');
        $attach('İmzalı.jpg');
        [$wrong, $right] = Contract::sole()->attachments()->get()->all();
        $page = route('contracts.show', $this->project->id);
        $drop = fn (string $reason, string $who = 'manager', int $line = 0) => $this->switchTo($who)->from($page)->post(route('contracts.detach', [$this->project->id, $line ?: $wrong->id]), ['reason' => $reason]);
        $this->assertSame(2, substr_count($this->get($page)->assertOk()->getContent(), 'Bəli, sil'));
        $drop('')->assertRedirect("{$page}#sil{$wrong->id}")->assertSessionHasErrorsIn("sil{$wrong->id}", ['reason' => 'Səbəbi yazın.']);
        foreach (['estimator', 'finance'] as $who) {
            $this->switchTo($who)->get($page)->assertOk()->assertSee('İmzalı.jpg')->assertDontSee('Bəli, sil');
            $drop('Səhvdir', $who)->assertForbidden();
        }
        $this->assertSame(2, Contract::sole()->attachments()->count());

        $drop('Başqa layihənindir')->assertRedirect($page)->assertSessionHas('success', 'Fayl silindi.');
        $this->assertSame([[$right->id], false, true], [Contract::sole()->attachments()->pluck('id')->all(), Storage::disk('local')->exists($wrong->path), Storage::disk('local')->exists($right->path)]);
        $said = 'Müqavilə № M-15: fayl silindi: Başqa müqavilə.jpg. Səbəb: Başqa layihənindir';
        $this->assertSame($said, LogEntry::latest('id')->value('text'));
        // The button was pressed twice.
        $drop('Başqa layihənindir')->assertRedirect($page)->assertSessionHas('success');
        $this->assertSame(1, LogEntry::where('text', $said)->count());

        // The file of something else is not taken away here, and neither is one of a closed project.
        $photo = $this->spend('5', ['photo' => $this->picture()])->attachments()->sole();
        $drop('Səhvdir', line: $photo->id);
        $this->project->update(['status' => 'closed']);
        $drop('Səhvdir', line: $right->id)->assertRedirect(route('projects.show', $this->project->id));
        $this->get($page)->assertOk()->assertDontSee('Bəli, sil');
        $this->project->members()->detach($this->people['manager']);
        $drop('Səhvdir', line: $right->id)->assertNotFound();
        $this->assertSame([$right->id, $photo->id], Attachment::orderBy('id')->pluck('id')->all());
    }

    public function test_the_planned_cost_is_seen_only_by_those_who_see_costs(): void
    {
        $this->line('1', '100', more: ['purchase_price' => '17.35', 'labor_price' => '6.47']);
        $this->sign($this->project)->assertSessionHasNoErrors();
        foreach (['director' => true, 'manager' => false, 'estimator' => false, 'finance' => false] as $who => $sees) {
            $page = $this->switchTo($who)->get(route('contracts.show', $this->project->id))->assertOk()->getContent();
            $this->assertSame([$sees, $sees], [str_contains($page, azn('2382')), str_contains($page, 'maya')], $who);
        }
    }

    public function test_what_the_customer_still_has_to_pay_stands_on_the_contract(): void
    {
        $this->line('1', '1000', more: ['sale_price' => '200']);
        $this->sign($this->project, ['amount' => '200000'])->assertSessionHasNoErrors();
        $said = fn (string $who) => $this->said($this->switchTo($who)->get(route('contracts.show', $this->project->id))->assertOk());
        $left = 'Hələ görülməmiş işlərin pulu da bu qalığa daxil ola bilər.';
        $this->assertStringContainsString('Məbləğ, ƏDV-siz 200 000,00 AZN Sifarişçidən gəlib 0,00 AZN Müqavilə üzrə qalan məbləğ 200 000,00 AZN', $said('finance'));

        $bank = $this->account();
        $this->income($bank, '20000');
        $this->income($bank, '15000');
        // What was turned back has not come, and the money of another project is not about this contract.
        $this->reverse($this->income($bank, '700'))->assertSessionHasNoErrors();
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['finance']);
        $this->income($bank, '900', ['project_id' => $other->id]);
        foreach (['director', 'finance', 'manager'] as $who) {
            $this->assertStringContainsString('Məbləğ, ƏDV-siz 200 000,00 AZN Sifarişçidən gəlib 35 000,00 AZN Müqavilə üzrə qalan məbləğ 165 000,00 AZN', $said($who), $who);
            $this->assertStringContainsString($left, $said($who), $who);
        }

        // What has come is told to those who settle with the customers, and the manager of the project does. Whoever only writes the estimates sees the contract alone, with the prices of the company too.
        foreach ([false, true] as $costs) {
            $this->people['estimator']->forceFill(['can_view_costs' => $costs])->save();
            $this->assertStringContainsString('Məbləğ, ƏDV-siz 200 000,00 AZN', $said('estimator'));
            foreach (['Sifarişçidən gəlib', '35 000,00', '165 000,00', $left] as $secret) {
                $this->assertStringNotContainsString($secret, $said('estimator'));
            }
        }

        // More than was agreed is no debt with a minus.
        $this->income($bank, '165000.01');
        $this->assertStringContainsString('Sifarişçidən gəlib 200 000,01 AZN Artıq ödəniş 0,01 AZN', $page = $said('director'));
        $this->assertStringNotContainsString($left, $page);
    }

    /** What is left of a change once it is decided. The way there is tested in ChangeApprovalTest. */
    private function changed(string $amount, int $days, string $status = 'approved'): Change
    {
        $change = new Change([
            'project_id' => $this->project->id, 'number' => Change::where('project_id', $this->project->id)->max('number') + 1, 'what' => 'Sifarişçi əlavə iş istəyib', 'asked_by' => 'phone',
            'user_id' => $this->people['foreman']->id, 'form_key' => $this->key(),
        ]);
        $change->forceFill(['status' => $status, 'amount' => $amount, 'days' => $days, 'decided_by' => $this->people['director']->id, 'decided_at' => now()])->save();

        return $change;
    }

    /** @return array{string, string} the sum and the last day as they are now */
    private function now(): array
    {
        $contract = Project::findOrFail($this->project->id)->contract;

        return [azn($contract->sum()), $contract->endsOn()->format('d.m.Y')];
    }

    public function test_the_sum_and_the_last_day_are_what_was_signed_and_all_approved_changes(): void
    {
        $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->sign($this->project, ['amount' => '200000', 'ends_on' => '2027-06-30'])->assertSessionHasNoErrors();
        $this->assertSame([azn('200000'), '30.06.2027'], $this->now());

        // What waits, was refused or taken back counts for nothing.
        foreach (['counting', 'deciding', 'asked', 'refused', 'withdrawn'] as $status) {
            $this->changed('500', 9, $status);
        }
        $this->assertSame([azn('200000'), '30.06.2027'], $this->now());

        $this->changed('1000', 3);
        $this->assertSame([azn('201000'), '03.07.2027'], $this->now());
        // The Sunday in between is no working day: with five days it ends on 06.07.2027.
        $this->changed('-950.50', 2);
        $this->assertSame([azn('200049.50'), '06.07.2027'], $this->now());
        $this->changed('0', -5);
        $this->assertSame([azn('200049.50'), '30.06.2027'], $this->now());
        // Nothing of it is stored in the contract.
        $contract = Contract::sole();
        $this->assertSame(['200000.00', '2027-06-30', '200000.00'], [$contract->amount, $contract->ends_on->format('Y-m-d'), $contract->estimate_amount]);
    }

    public function test_a_contract_that_ends_on_a_sunday_keeps_its_day_until_a_change_moves_it(): void
    {
        $this->line('1', '100');
        $this->sign($this->project, ['ends_on' => '2027-01-31'])->assertSessionHasNoErrors();
        $this->changed('100', 0);
        $this->assertSame([azn('2300'), '31.01.2027'], $this->now());
        $this->changed('0', 1);
        $this->assertSame([azn('2300'), '01.02.2027'], $this->now());
    }

    /** The staff may plan a project for itself. Then its page and its form say both days, and nobody takes one for the other. */
    public function test_the_card_of_a_project_names_the_day_of_the_contract_where_it_has_another_one(): void
    {
        $this->line('1', '100');
        [$card, $form] = [route('projects.show', $this->project->id), route('projects.edit', $this->project->id)];
        $says = fn (string $who, string $url) => preg_match('~Müqavilə üzrə son gün: \d\d\.\d\d\.\d{4}~u', $this->said($this->switchTo($who)->get($url)->assertOk()), $found) ? $found[0] : null;
        $this->assertSame([null, null], [$says('manager', $card), $says('manager', $form)]);

        $this->sign($this->project, ['ends_on' => '2027-06-30'])->assertSessionHasNoErrors();
        $this->project->refresh()->update(['ends_on' => '2027-06-30']);
        // One day is enough where both are the same. Who is about to change it in the form reads that the contract stays.
        $this->assertSame([null, 'Müqavilə üzrə son gün: 30.06.2027'], [$says('manager', $card), $says('manager', $form)]);
        $this->assertStringContainsString('Burada yazılan gün müqaviləni dəyişmir.', $this->said($this->get($form)));

        $this->project->update(['ends_on' => '2027-06-01']);
        $this->changed('0', 3);
        foreach (['director', 'manager', 'estimator', 'foreman', 'finance'] as $who) {
            $this->assertSame('Müqavilə üzrə son gün: 03.07.2027', $says($who, $card), $who);
        }
        $this->assertSame([null, null, 'Müqavilə üzrə son gün: 03.07.2027'], [$says('buyer', $card), $says('storekeeper', $card), $says('manager', $form)]);
        // Nothing is said about the day of a project that has none.
        $this->project->update(['ends_on' => null]);
        $this->assertNull($says('manager', $card));
    }

    public function test_every_page_shows_the_present_sum_and_the_present_last_day(): void
    {
        $line = $this->line('1', '8000', more: ['sale_price' => '25']);
        $this->project->update(['ends_on' => '2027-07-03']);
        $this->sign($this->project, ['amount' => '200000', 'ends_on' => '2027-06-30'])->assertSessionHasNoErrors();
        $this->income($this->account(), '35000');
        $page = fn (string $who, string $url) => $this->said($this->switchTo($who)->get($url)->assertOk());
        $contract = route('contracts.show', $this->project->id);
        $before = $page('director', $contract);
        $this->assertStringContainsString('Məbləğ, ƏDV-siz 200 000,00 AZN Sifarişçidən gəlib 35 000,00 AZN Müqavilə üzrə qalan məbləğ 165 000,00 AZN Müddət 23.12.2026 – 30.06.2027 Smetaların cəmi, indi 200 000,00 AZN', $before);
        $this->assertStringNotContainsString('İlkin', $before);

        $this->changed('700', 1);
        $this->changed('300', 2);
        // The first numbers stand beside the present ones.
        $after = $page('director', $contract);
        $this->assertStringContainsString('İndiki məbləğ, ƏDV-siz 201 000,00 AZN İlkin məbləğ 200 000,00 AZN Sifarişçidən gəlib 35 000,00 AZN Müqavilə üzrə qalan məbləğ 166 000,00 AZN Müddət 23.12.2026 – 03.07.2027 İlkin son gün 30.06.2027', $after);
        $this->assertStringContainsString('Plan maya dəyəri (müqavilə günü) 136 000,00 AZN Plan maya dəyəri, indi 136 000,00 AZN', $after);
        $this->assertStringNotContainsString('maya', $page('manager', $contract));

        $this->assertStringContainsString('işin müddəti 23.12.2026 – 03.07.2027 201 000,00 AZN', $page('finance', route('projects.show', $this->project->id)));
        $this->assertStringContainsString('Müqavilə № M-15, 23.12.2026, 201 000,00 AZN', $page('manager', route('customers.edit', $this->project->customer_id)));

        // The customer reads the days of the contract, not those that the staff has planned for itself.
        $this->project->update(['starts_on' => '2027-01-10', 'ends_on' => '2027-05-01']);
        foreach (['customer', 'manager'] as $who) {
            $cabinet = $page($who, route('cabinet.show', $this->project->id));
            $this->assertStringContainsString('Başlama tarixi 23.12.2026 Bitmə tarixi 03.07.2027', $cabinet, $who);
            $this->assertStringNotContainsString('05.2027', $cabinet, $who);
        }

        // Another file for the estimate.
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $estimate = $this->project->estimates()->sole();
        $this->switchTo('estimator')->post(route('estimates.renew', $estimate->id), ['file' => $this->workbook([$this->row('1', 'Dam örtüyü', '8000', ['sale_price' => '25', 'purchase_price' => '13'])])])->assertSessionHasNoErrors();
        $this->assertStringContainsString('müqavilənin məbləği (201 000,00 AZN) dəyişmir', $page('estimator', route('estimates.compare', $estimate->id)));

        // The schedule is measured by the present last day.
        $this->planned($line, '8000', '2027-06-01', '2027-07-02');
        $review = route('schedule.review', $this->project->id);
        $this->assertStringNotContainsString('müqavilə üzrə son gün', $page('manager', $review));
        $this->planned($this->line('2', '10'), '10', '2027-06-01', '2027-07-05');
        $this->assertStringContainsString('müqavilə üzrə son gün 03.07.2027', $page('manager', $review));
    }

    public function test_the_first_customers_card_asks_the_database_as_often_for_one_contract_as_for_many(): void
    {
        $count = function (): int {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->switchTo('manager')->get(route('customers.edit', $this->project->customer_id))->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->line('1', '100');
        $this->sign($this->project)->assertSessionHasNoErrors();
        $this->changed('10', 1);
        $one = $count();
        foreach (['M-16', 'M-17'] as $number) {
            $this->project = $this->makeProject("Obyekt {$number}");
            $this->project->members()->attach($this->people['manager']);
            $this->sign($this->project, ['number' => $number, 'amount' => '500'])->assertSessionHasNoErrors();
            $this->changed('10', 1);
        }
        $this->assertSame($one, $count());
    }

    public function test_a_correction_changes_the_first_numbers_and_the_approved_changes_stay_on_top(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->contract($tender, ['ends_on' => '2027-06-30']);
        $this->project = $tender;
        $url = route('contracts.edit', $tender->id);
        $this->assertStringNotContainsString('İmzalanan ilk', $this->said($this->switchTo('manager')->get($url)));
        $this->changed('1000', 3);
        $tender->update(['ends_on' => '2027-07-03']);
        $form = $this->said($this->switchTo('manager')->get($url));
        $this->assertStringContainsString('İmzalanan ilk məbləği düzəldirsiniz. Təsdiqlənmiş dəyişikliklərlə birlikdə indi 3 200,00 AZN-dir.', $form);
        $this->assertStringContainsString('İmzalanan ilk tarixi düzəldirsiniz. Təsdiqlənmiş dəyişikliklərlə birlikdə son gün indi 03.07.2027.', $form);

        $correct = fn (array $more) => $this->switchTo('manager')->put($url, [...$this->contractForm(['starts_on' => '2026-12-23', ...$more]), 'reason' => 'Səhv yazılıb', 'version' => $this->versionOf($url)]);
        $correct(['amount' => '2500', 'difference_reason' => 'Razılaşma', 'ends_on' => '2027-07-30'])->assertSessionHas('success', 'Müqavilə düzəldildi. Layihənin tarixləri də dəyişdi.');
        // Saturday, Monday and Tuesday come after the new day.
        $this->assertSame([azn('3500'), '03.08.2027'], $this->now());
        $this->assertSame('2027-08-03', $tender->refresh()->ends_on->format('Y-m-d'));
        // A day that somebody has planned for the project stays.
        $tender->update(['ends_on' => '2027-07-30']);
        $correct(['ends_on' => '2027-06-30'])->assertSessionHas('success', 'Müqavilə düzəldildi.');
        $this->assertSame([[azn('3200'), '03.07.2027'], '2027-07-30'], [$this->now(), $tender->refresh()->ends_on->format('Y-m-d')]);

        // The first numbers cannot be so small that the changes make less than nothing of them. Of 100 working days 3 are there already: 16 weeks and one day are left.
        $this->changed('-3000', -100);
        $correct(['amount' => '1999,99', 'difference_reason' => 'x', 'ends_on' => '2027-06-30'])->assertSessionHasErrors(['amount' => 'Təsdiqlənmiş dəyişikliklərlə birlikdə müqavilənin məbləği sıfırdan az olur. Məbləği yoxlayın.']);
        $correct(['ends_on' => '2027-04-14'])->assertSessionHasErrors(['ends_on' => 'Təsdiqlənmiş dəyişikliklərlə birlikdə müqavilənin son günü ilk günündən əvvəl olur. Tarixi yoxlayın.']);
        $this->assertSame([azn('200'), '09.03.2027'], $this->now());
        $correct(['amount' => '2000', 'difference_reason' => 'x', 'ends_on' => '2027-04-15'])->assertSessionHasNoErrors();
        $this->assertSame([azn('0'), '23.12.2026'], $this->now());
    }

    public function test_a_new_purchase_price_does_not_touch_the_contract(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $contract = $this->contract($tender);
        $estimate = $tender->estimates()->sole();
        $line = $estimate->lines()->sole();
        $url = route('estimates.prices', $estimate->id);
        $this->switchTo('estimator')->post($url, ['version' => $this->versionOf($url), 'lines' => [$line->id => ['purchase' => '14', 'labor' => '5']]])->assertSessionHasNoErrors();
        $this->assertSame(['14.0000', '22.0000'], [$line->refresh()->purchase_price, $line->sale_price]);
        $this->assertSame(['2200.00', '2200.00', '1700.00', '1900.00', '2200.00'], [$contract->refresh()->amount, $contract->offer->amount, $contract->budget, (string) Totals::of($tender)->cost, (string) Totals::of($tender)->sale]);
    }

    public function test_after_the_contract_the_tender_can_only_be_read(): void
    {
        $tender = $this->tender();
        $offer = $this->offer($tender);
        $this->contract($tender);
        $page = route('tenders.show', $tender->id);
        $this->switchTo('director')->get($page)->assertOk()->assertSee('Müqavilə imzalanıb')->assertSee(route('projects.show', $tender->id))->assertDontSee('yenidən aç')->assertDontSee('Düzəliş et')->assertDontSee('Yeni versiya hazırla');
        $locked = 'Müqavilə yazılıb. Tender artıq dəyişmir.';
        foreach ([
            ['post', route('tenders.reopen', $tender->id), ['reason' => 'x']], ['put', route('tenders.edit', $tender->id), $this->tenderForm()], ['post', route('offers.start', $tender->id), ['form_key' => $this->key()]],
            ['post', route('tenders.outcome', $tender->id), ['outcome' => 'lost', 'decided_on' => '2026-12-23', 'reason' => 'x']], ['post', route('offers.submit', $offer->id), ['submitted_on' => '2026-12-23']],
        ] as [$method, $url, $form]) {
            $this->{$method}($url, $form)->assertSessionHasErrors(['project' => $locked]);
        }
        foreach (['tenders.edit', 'tenders.outcome', 'estimates.blank'] as $form) {
            $this->get(route($form, $tender->id))->assertRedirect($page)->assertSessionHas('warning', $locked);
        }
        $this->assertSame([1, 'preparing'], [$tender->offers()->count(), $tender->refresh()->status]);

        // No estimate can be added to the project now, not even with all its prices: more work is a change of the contract.
        $this->post(route('estimates.upload', $tender->id), ['file' => $this->workbook([[1, 'B01', 'Dam işləri', 'Mismar', null, 'Material', 'kq', 10, 3, 2, 0]], 'S-9')])->assertRedirect(route('projects.show', $tender->id))->assertSessionHas('warning', Estimate::NO_MORE);
        $this->assertSame(0, ImportDraft::count());
    }

    /** In a tender a line may have no price yet, and in what was signed it may not. */
    public function test_a_file_looked_at_before_the_contract_is_not_saved_after_it(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->switchTo('estimator')->post(route('estimates.upload', $tender->id), ['file' => $this->workbook([[1, 'B01', 'Dam işləri', 'Mismar', null, 'Material', 'kq', 10, null, 2, 0]], 'S-9')])->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        $this->accept($tender);
        $this->switchTo('estimator')->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasErrors('project');
        $this->sign($tender)->assertSessionHasNoErrors();
        $this->switchTo('estimator')->post(route('estimates.store', $draft->id), $draft->data['info'])->assertSessionHasErrors(['project' => Estimate::NO_MORE]);
        $this->assertSame([1, 0], [$tender->estimates()->count(), DB::table('estimate_lines')->whereNull('sale_price')->count()]);
    }

    public function test_a_closed_project_keeps_its_contract_as_it_is(): void
    {
        $this->line('1', '100');
        $this->sign($this->project)->assertSessionHasNoErrors();
        $url = route('contracts.edit', $this->project->id);
        $version = $this->versionOf($url);
        $this->project->update(['status' => 'closed']);
        $this->get(route('contracts.show', $this->project->id))->assertOk()->assertDontSee('Düzəliş et')->assertDontSee('Faylı əlavə et');
        $this->get($url)->assertRedirect(route('projects.show', $this->project->id));
        $this->put($url, [...$this->contractForm(['number' => 'X', 'reason' => 'x']), 'version' => $version])->assertRedirect(route('projects.show', $this->project->id));
        $this->post(route('contracts.attach', $this->project->id), ['file' => $this->picture()])->assertRedirect(route('projects.show', $this->project->id));
        $this->assertSame(['M-15', 0], [Contract::sole()->number, Contract::sole()->attachments()->count()]);
        $other = $this->makeProject('Bağlı');
        $other->update(['status' => 'closed']);
        $this->switchTo('director')->get(route('contracts.create', $other->id))->assertRedirect(route('projects.show', $other->id));
        $this->assertSame(1, Estimate::where('project_id', $other->id)->count());
    }
}
