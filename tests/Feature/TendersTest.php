<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\LogEntry;
use App\Models\Notice;
use App\Models\Project;
use App\Models\Tender;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\BuildsProject;
use Tests\TestCase;
use ZipArchive;

/** A state tender or a private order, from the first card to the customer's answer. */
class TendersTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function state(string $name = 'Təhsil Nazirliyi'): Customer
    {
        return Customer::create(['name' => $name, 'sector' => 'state']);
    }

    private function stateOf(Project $tender): string
    {
        $page = $this->switchTo('manager')->get(route('tenders.show', $tender->id))->assertOk()->getContent();

        return preg_match('/<span class="tag \w*">([^<]+)<\/span>\s*<h1>/', $page, $found) ? $found[1] : '';
    }

    public function test_a_private_order_needs_no_number_and_a_state_tender_does(): void
    {
        $this->assertSame(['L-002', 'tender', null], [($order = $this->tender())->code, $order->status, $order->tender->number]);
        $form = $this->tenderForm(['customer_id' => $this->state()->id, 'name' => 'Məktəb təmiri', 'due_on' => '2027-01-15']);
        $this->switchTo('manager')->from(route('tenders.create'))->followingRedirects()->post(route('tenders.create'), $form)->assertSee('Məktəb təmiri')->assertSee('2027-01-15')
            ->assertSeeInOrder(['Tender nömrəsi', 'Dövlət sifarişçisi üçün tender nömrəsini yazın.', 'Təklifin son tarixi']);
        $this->assertSame(1, Tender::count());
        $this->post(route('tenders.create'), [...$form, 'number' => 'DT-2026/118'])->assertSessionHasNoErrors();
        $tender = Tender::latest('id')->first();
        $this->get(route('tenders.show', $tender->project_id))->assertOk()->assertSee('L-003')->assertSee('DT-2026/118')->assertSee('15.01.2027')->assertSee('23 gün qalıb')->assertSee('Təhsil Nazirliyi');

        // The number cannot be taken away later either.
        $edit = route('tenders.edit', $tender->project_id);
        $this->put($edit, [...$form, 'number' => '', 'version' => $this->versionOf($edit)])->assertSessionHasErrors('number');
        $this->assertSame('DT-2026/118', $tender->refresh()->number);
    }

    public function test_two_orders_with_the_same_name_are_two_cards(): void
    {
        [$first, $second] = [$this->tender(), $this->tender(line: ['quantity' => '40'])];
        $this->assertSame([$first->name, $first->customer_id], [$second->name, $second->customer_id]);
        $this->assertSame(['L-002', 'L-003'], [$first->code, $second->code]);
        $this->assertSame([['100.0000'], ['40.0000']], array_map(fn (Project $tender) => $tender->estimates()->sole()->lines()->pluck('quantity')->all(), [$first, $second]));
        $this->switchTo('manager')->get(route('tenders'))->assertSeeInOrder(['L-003', 'L-002']);
        $this->get(route('estimates.show', $first->estimates()->sole()->id))->assertSee('100 m²')->assertDontSee('40 m²');
    }

    public function test_a_second_press_opens_the_same_card(): void
    {
        $form = $this->tenderForm();
        $this->switchTo('manager');
        foreach (['success', 'warning'] as $answer) {
            $this->post(route('tenders.create'), $form)->assertRedirect(route('tenders.show', $this->project->id + 1))->assertSessionHas($answer);
        }
        $this->assertSame([1, 2], [Tender::count(), Project::count()]);
    }

    public function test_a_tender_is_nowhere_among_the_projects(): void
    {
        $tender = $this->tender(['name' => 'Kərpic zavodu', 'number' => 'ZX-9']);
        $tender->members()->syncWithoutDetaching(array_column($this->people, 'id'));
        $item = $tender->estimates()->sole()->lines()->sole();
        foreach (['director', 'manager', 'estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'admin', 'customer'] as $role) {
            $this->switchTo($role)->get(route('home'))->assertDontSee('Kərpic zavodu');
            foreach (['projects.show', 'projects.edit', 'requests', 'requests.create', 'stock', 'reports', 'reports.create', 'orders.create', 'receipts.create', 'tasks.create', 'cabinet.show', 'cabinet.files', 'contracts.show'] as $page) {
                $this->assertContains($this->get(route($page, $tender->id))->getStatusCode(), [403, 404], "{$page} for {$role}");
            }
        }
        $this->switchTo('storekeeper')->get(route('stock.item', [$tender->id, $item->ref()]))->assertNotFound();
        foreach (['panel', 'control', 'tasks', 'invoices', 'payments', 'expenses', 'cash', 'purchases', 'journal'] as $page) {
            $seen = $this->switchTo('director')->get(route($page))->assertOk();
            $page === 'journal' ? $seen->assertSee('L-002') : $seen->assertDontSee('Kərpic zavodu')->assertDontSee('L-002');
        }
        // Only the search finds it, and only for those who see tenders.
        foreach (['kerpic', 'zx-9', 'l-002'] as $word) {
            $this->switchTo('estimator')->get(route('search', ['q' => $word]))->assertSee('Tenderlər')->assertSee('Kərpic zavodu')->assertSee(route('tenders.show', $tender->id));
            $this->switchTo('foreman')->get(route('search', ['q' => $word]))->assertDontSee('Kərpic zavodu');
        }
        $this->switchTo('estimator')->get(route('search', ['q' => 'Dam örtüyü']))->assertDontSee('L-002');
    }

    public function test_the_state_is_seen_from_what_has_been_done(): void
    {
        $this->switchTo('manager')->post(route('tenders.create'), $this->tenderForm())->assertSessionHasNoErrors();
        $tender = Tender::sole()->project;
        $this->assertSame('Yeni', $this->stateOf($tender));
        $this->post(route('estimates.blank', $tender->id), ['number' => '1', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertForbidden();
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('estimator')->post(route('estimates.blank', $tender->id), ['number' => '1', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $this->assertSame('Yoxlanılır', $this->stateOf($tender));
        $this->line('1', '100', project: $tender->refresh());
        $first = $this->draftOffer($tender);
        $this->assertSame('Qiymətləndirilir', $this->stateOf($tender));
        $this->post(route('offers.submit', $first->id), ['submitted_on' => '2026-12-23'])->assertSessionHasErrors('project');
        $this->offer($tender);
        $this->assertSame('Qiymətləndirilir', $this->stateOf($tender));
        $this->post(route('offers.submit', $first->id), ['submitted_on' => '2026-12-23'])->assertSessionHasNoErrors();
        $this->assertSame('Təqdim edilib', $this->stateOf($tender));
        // The customer asks for another version: it is being priced again.
        $this->draftOffer($tender);
        $this->assertSame('Qiymətləndirilir', $this->stateOf($tender));
        $this->offer($tender);
        $this->accept($tender);
        $this->assertSame('Qəbul edilib', $this->stateOf($tender));
        $this->get(route('tenders'))->assertSee('Anbar binası')->assertSee('Qəbul edilib');
    }

    public function test_the_list_starts_with_what_has_to_be_handed_in_first(): void
    {
        foreach (['Uzaq' => '2027-03-01', 'Keçib' => '2026-12-20', 'Yaxın' => '2026-12-26', 'Tarixsiz' => null] as $name => $day) {
            $this->tender(['name' => $name, 'due_on' => $day]);
        }
        $waiting = $this->tender(['name' => 'Verilib', 'due_on' => '2026-12-24']);
        $offer = $this->offer($waiting);
        $this->switchTo('manager')->post(route('offers.submit', $offer->id), ['submitted_on' => '2026-12-22'])->assertSessionHasNoErrors();
        $this->get(route('tenders'))->assertSeeInOrder(['Keçib', 'vaxtı keçib', 'Yaxın', '3 gün qalıb', 'Uzaq', 'Verilib', 'Tarixsiz'])->assertDontSee('1 gün qalıb');
        $this->get(route('tenders', ['hal' => 'arxiv']))->assertSee('Arxivdə hələ tender yoxdur');
    }

    public function test_a_lost_tender_stays_in_the_archive_with_the_day_the_reason_and_the_files(): void
    {
        $tender = $this->tender();
        $this->offer($tender);
        $this->switchTo('manager')->post(route('tenders.attach', $tender->id), ['files' => [$this->picture('plan.jpg')]])->assertSessionHasNoErrors();
        $file = Attachment::where('attachable_type', 'tender')->sole();
        $page = route('tenders.outcome', $tender->id);
        $this->get($page)->assertOk()->assertSee('Versiya 1, '.azn('2200').' AZN');
        $this->post($page, ['outcome' => '', 'decided_on' => '2026-12-23'])->assertSessionHasErrors(['outcome' => 'Nəticəni seçin.']);
        $this->post($page, ['outcome' => 'lost', 'decided_on' => '2026-12-23', 'reason' => ''])->assertSessionHasErrors(['reason' => 'Səbəbi yazın.']);
        $this->post($page, ['outcome' => 'lost', 'decided_on' => '2026-12-24', 'reason' => 'Qiymət baha idi'])->assertSessionHasErrors('decided_on');
        $this->post($page, ['outcome' => 'accepted', 'decided_on' => '2026-12-23'])->assertSessionHasErrors(['offer_id' => 'Sifarişçinin qəbul etdiyi versiyanı seçin.']);
        $this->assertNull($tender->tender->refresh()->outcome);
        $this->post($page, ['outcome' => 'lost', 'decided_on' => '2026-12-22', 'reason' => 'Qiymət baha idi'])->assertSessionHasNoErrors();

        $this->get(route('tenders'))->assertDontSee('Anbar binası');
        $this->get(route('tenders', ['hal' => 'arxiv']))->assertSee('Anbar binası')->assertSee('Uduzulub')->assertSee('22.12.2026, Qiymət baha idi');
        $this->get(route('tenders.show', $tender->id))->assertSee('Uduzulub: 22.12.2026')->assertSee('Səbəb: Qiymət baha idi')->assertSee('plan.jpg')->assertSee('Versiya 1');
        $this->get(route('files.show', $file->id))->assertOk();
        $this->get(route('contracts.create', $tender->id))->assertRedirect(route('tenders.show', $tender->id));

        // Nothing in it changes until it is opened again, and for that a reason is needed too.
        $this->get($page)->assertRedirect(route('tenders.show', $tender->id))->assertSessionHas('warning');
        $this->get(route('tenders.edit', $tender->id))->assertRedirect(route('tenders.show', $tender->id));
        $this->delete(route('tenders.detach', [$tender->id, $file->id]))->assertSessionHasErrors('project');
        $this->put(route('tenders.edit', $tender->id), $this->tenderForm(['name' => 'Başqa ad']))->assertSessionHasErrors('project');
        $this->switchTo('estimator')->post(route('offers.start', $tender->id), ['form_key' => $this->key()])->assertSessionHasErrors('project');
        $this->get(route('estimates.create', $tender->id))->assertRedirect(route('tenders.show', $tender->id));
        $this->assertSame(['Anbar binası', 1, 1], [$tender->refresh()->name, Attachment::whereKey($file->id)->count(), $tender->offers()->count()]);
        $this->switchTo('manager')->post(route('tenders.reopen', $tender->id), ['reason' => ' '])->assertSessionHasErrorsIn('ac', ['reason' => 'Səbəbi yazın.']);
        $this->post(route('tenders.reopen', $tender->id), ['reason' => 'Sifarişçi qayıtdı'])->assertSessionHasNoErrors();
        $this->assertSame(['tender', null, null, null], [$tender->refresh()->status, $tender->tender->outcome, $tender->tender->decided_on, $tender->tender->reason]);
        $this->assertSame('Tender yenidən açıldı. Səbəb: Sifarişçi qayıtdı. Əvvəlki nəticə: Uduzulub, 22.12.2026, Qiymət baha idi', LogEntry::latest('id')->value('text'));
        $this->post(route('tenders.reopen', $tender->id), ['reason' => 'x'])->assertSessionHasErrors('project');
    }

    public function test_without_an_approved_version_nothing_can_be_accepted(): void
    {
        $tender = $this->tender();
        $draft = $this->draftOffer($tender);
        $page = route('tenders.outcome', $tender->id);
        $this->switchTo('manager')->get($page)->assertOk()->assertDontSee('<option value="accepted"', false)->assertSee('İmtina edilib');
        $this->post($page, ['outcome' => 'accepted', 'decided_on' => '2026-12-23', 'offer_id' => $draft->id])->assertSessionHasErrors(['offer_id' => 'Təsdiqlənmiş versiyanı seçin.']);
        // A version of another tender is no answer either.
        $other = $this->offer($this->tender());
        $this->switchTo('manager')->post($page, ['outcome' => 'accepted', 'decided_on' => '2026-12-23', 'offer_id' => $other->id])->assertSessionHasErrors('offer_id');
        $this->assertNull($tender->tender->refresh()->outcome);
        $this->post($page, ['outcome' => 'declined', 'decided_on' => '2026-12-23', 'reason' => 'İşçi yoxdur'])->assertSessionHasNoErrors();
        $this->get(route('tenders', ['hal' => 'arxiv']))->assertSee('İmtina edilib');
    }

    private function office(string $inside, array $more = []): string
    {
        $path = $this->tempFile();
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ([$inside, ...$more] as $name) {
            $zip->addFromString($name, '<x/>');
        }
        $zip->close();

        return file_get_contents($path);
    }

    public function test_the_customers_papers_are_kept_and_everything_else_is_refused(): void
    {
        $tender = $this->tender();
        $url = route('tenders.attach', $tender->id);
        $book = $this->tempFile();
        (new Xlsx(new Spreadsheet))->save($book);
        $good = [
            $this->upload('Şərtnamə.pdf', "%PDF-1.4\nşərt"), $this->upload('Tapşırıq.docx', $this->office('word/document.xml')), $this->upload('Smeta.xlsx', file_get_contents($book)),
            $this->upload('Plan.dwg', "AC1032\0\0çertyoj"), $this->picture('Sahə.jpg'),
        ];
        $answer = $this->switchTo('estimator')->from(route('tenders.show', $tender->id))->post($url, ['files' => $good])->assertSessionHasNoErrors();
        $this->assertSaidIn('fayllar', '5 fayl əlavə edildi.', $answer);
        $files = $tender->tender->attachments()->get();
        $this->assertSame(['pdf', 'docx', 'xlsx', 'dwg', 'jpg'], $files->map(fn (Attachment $file) => pathinfo($file->path, PATHINFO_EXTENSION))->all());
        // Exactly the same bytes come back. What a browser cannot show safely is only saved.
        foreach ($files as $index => $file) {
            $response = $this->get(route('files.show', $file->id))->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
            $this->assertSame(file_get_contents($good[$index]->getRealPath()), $response->streamedContent());
            $this->assertStringStartsWith($index % 4 === 0 ? 'inline' : 'attachment', $response->headers->get('Content-Disposition'));
        }
        $this->assertSaidIn('fayllar', 'Bu fayl artıq əlavə edilib.', $this->from(route('tenders.show', $tender->id))->post($url, ['files' => [$good[0]]]));

        $bad = [
            $this->upload('virus.pdf', "MZ\x90\0"), $this->upload('macro.docx', $this->office('word/document.xml', ['word/vbaProject.bin'])), $this->upload('page.html', '<html><script>alert(1)</script>'),
            $this->upload('arxiv.zip', $this->office('a.txt')), $this->upload('kohne.xls', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"), $this->upload('sekil.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'), $this->upload('bos.pdf', ''),
        ];
        foreach ($bad as $file) {
            $this->post($url, ['files' => [$good[4], $file]])->assertSessionHasErrorsIn('fayllar', ['files.1']);
        }
        foreach ([[], ['files' => []]] as $form) {
            $this->post($url, $form)->assertSessionHasErrorsIn('fayllar', ['files' => 'Fayl seçin.']);
        }
        $this->post($url, ['files' => ['x']])->assertSessionHasErrorsIn('fayllar', ['files.0']);
        $this->post($url, ['files' => 'x'])->assertStatus(400);
        $this->post($url, ['files' => array_map(fn (int $n) => $this->upload("{$n}.pdf", "%PDF-1.4\n{$n}"), range(1, 11))])->assertSessionHasErrorsIn('fayllar', ['files' => 'Bir dəfəyə ən çox 10 fayl əlavə etmək olar.']);
        $this->assertSame(5, $tender->tender->attachments()->count());

        // Taken away while the tender is in work; pressing twice is no mistake.
        foreach ([1, 2] as $press) {
            $this->assertSaidIn('fayllar', 'Fayl silindi.', $this->delete(route('tenders.detach', [$tender->id, $files[3]->id])));
        }
        $this->assertSame(4, $tender->tender->attachments()->count());
        Storage::disk('local')->assertMissing($files[3]->path);
    }

    public function test_a_file_that_is_refused_is_called_by_its_name(): void
    {
        $tender = $this->tender();
        $page = route('tenders.show', $tender->id);
        $send = fn (array $files) => $this->from($page)->followingRedirects()->post(route('tenders.attach', $tender->id), ['files' => $files])->assertOk();
        $good = $this->picture('sahə.jpg');
        $this->switchTo('estimator');
        $none = 'Heç bir fayl əlavə edilmədi. Uyğun faylları yenidən seçin.';
        $send([$good, UploadedFile::fake()->create('plan.pdf', 10241, 'application/pdf')])->assertSeeInOrder(['plan.pdf: 10 MB-dan böyükdür.', $none])->assertDontSee('sahə.jpg');
        $send([$good, $this->upload('kohne.xls', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1"), $this->upload('<b>.pdf', 'MZ')])->assertSeeInOrder(['kohne.xls: yalnız PDF, DOCX, XLSX, DWG, JPG və PNG qəbul edilir.', '&lt;b&gt;.pdf: yalnız PDF', $none], false);
        $send([new UploadedFile($good->getRealPath(), 'böyük.dwg', 'application/octet-stream', UPLOAD_ERR_INI_SIZE)])->assertSee('böyük.dwg: yüklənmədi. Ölçüsü 10 MB-dan çox olmamalıdır.');
        $this->assertSame(0, $tender->tender->attachments()->count());
        $send([])->assertSee('Fayl seçin.')->assertDontSee($none);
        $this->from($page)->post(route('tenders.attach', $tender->id), ['files' => []])->assertRedirect("{$page}#fayllar");
    }

    public function test_everybody_reads_what_comes_next_and_who_does_it(): void
    {
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        $this->switchTo('manager')->post(route('tenders.create'), $this->tenderForm())->assertSessionHasNoErrors();
        $tender = Tender::sole()->project;
        $next = function (string $who) use ($tender): array {
            $page = $this->switchTo($who)->get(route('tenders.show', $tender->id))->assertOk()->getContent();
            // The first section is about the offers. Above it there is one thing to do, and at most one orange button.
            $top = strstr($page, '<section>', true);
            $buttons = array_map(trim(...), preg_match_all('/class="btn"[^>]*>([^<]+)</', $page, $found) ? $found[1] : []);

            return [preg_match('/<p>([^<]+)<\/p>/', $top, $words) ? html_entity_decode($words[1]) : '', $buttons[0] ?? null, count($buttons)];
        };
        $all = fn () => array_map($next, ['manager', 'estimator']);
        $this->assertSame([['Növbəti addım: smeta mühəndisi smetanı yükləməlidir.', null, 0], ['Növbəti addım: smetanı yükləyin. Hazır smeta yoxdursa, işləri və materialları əl ilə yazın.', 'Smeta yüklə', 1]], $all());
        Estimate::create(['project_id' => $tender->id, 'number' => 'T-1', 'vat' => 'ƏDV-siz', 'file' => 'smeta.xlsx', 'user_id' => $this->people['estimator']->id]);
        $this->line('1', '100', project: $tender->refresh());
        $this->assertSame([['Növbəti addım: smeta mühəndisi qiymət təklifini hazırlamalıdır.', null, 0], ['Növbəti addım: smeta əsasında sifarişçi üçün qiymət təklifi hazırlayın.', 'Qiymət təklifi hazırla', 1]], $all());
        $offer = $this->draftOffer($tender);
        $this->assertSame([['Növbəti addım: smeta mühəndisi qiymətləri yazıb təklifi təsdiqə göndərməlidir.', 'Təklifi aç (versiya 1)', 1], ['Növbəti addım: qiymətləri yazın və təklifi təsdiqə göndərin.', 'Təklifi aç (versiya 1)', 1]], $all());
        $send = fn () => $this->switchTo('estimator')->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $send();
        $waits = ['Növbəti addım: rəhbər təklifi təsdiqləməlidir.', 'Təklifi aç (versiya 1)', 1];
        $this->assertSame([$waits, $waits, ['Növbəti addım: təklifi yoxlayın və təsdiqləyin.', 'Təklifi aç (versiya 1)', 1]], [...$all(), $next('director')]);
        $this->switchTo('director')->post(route('offers.back', $offer->id), ['reason' => 'Baha'])->assertSessionHasNoErrors();
        $this->assertSame([['Növbəti addım: rəhbər təklifi geri qaytarıb. Smeta mühəndisi qiymətləri düzəltməlidir.', 'Təklifi aç (versiya 1)', 1], ['Növbəti addım: rəhbər təklifi geri qaytarıb. Qiymətləri düzəldin.', 'Təklifi aç (versiya 1)', 1]], $all());
        $send();
        $this->approveOffer($offer)->assertSessionHasNoErrors();
        $this->assertSame([['Növbəti addım: təklifi sifarişçiyə göndərin və təqdim etdiyiniz günü yazın.', 'Təklifi aç (versiya 1)', 1], ['Növbəti addım: layihə rəhbəri təklifi sifarişçiyə təqdim etməlidir.', 'Təklifi aç (versiya 1)', 1]], $all());
        $this->switchTo('manager')->post(route('offers.submit', $offer->id), ['submitted_on' => '2026-12-23'])->assertSessionHasNoErrors();
        $this->assertSame([['Təklif sifarişçidədir. Cavab gələndə nəticəni yazın.', 'Nəticəni yaz', 1], ['Təklif sifarişçidədir, cavab gözlənilir.', null, 0]], $all());
        $this->accept($tender);
        $this->assertSame([['Növbəti addım: müqaviləni yazın. Bundan sonra tender layihəyə çevriləcək.', 'Müqaviləni yaz', 1], ['Növbəti addım: layihə rəhbəri müqaviləni yazmalıdır.', null, 0]], $all());
    }

    public function test_an_estimator_without_the_right_reads_what_is_missing_and_who_gives_it(): void
    {
        $this->people += ['novice' => $this->person('novice', [Role::Estimator])];
        $this->switchTo('manager')->post(route('tenders.create'), $this->tenderForm())->assertSessionHasNoErrors();
        ($tender = Tender::sole()->project)->members()->attach($this->people['novice']);
        $told = fn (): array => array_keys(array_filter(['novice', 'estimator', 'manager', 'director'], fn (string $who) => str_contains(
            $this->switchTo($who)->get(route('tenders.show', $tender->id))->assertOk()->getContent(),
            'Bunun üçün qiymətləri görmək icazəniz olmalıdır. Onu rəhbər “Əməkdaşlar” bölməsində verir.',
        )));
        $this->people['estimator']->forceFill(['can_view_costs' => true])->save();
        // Whose turn it is stands above it, and the button for it is missing only for the first of them.
        $this->assertSame([0], $told());
        $this->switchTo('novice')->get(route('tenders.show', $tender->id))->assertSee('smeta mühəndisi smetanı yükləməlidir.')->assertDontSee('Smeta yüklə</a>', false);
        Estimate::create(['project_id' => $tender->id, 'number' => 'T-1', 'vat' => 'ƏDV-siz', 'file' => 'smeta.xlsx', 'user_id' => $this->people['estimator']->id]);
        $this->line('1', '100', project: $tender->refresh());
        $this->assertSame([0], $told());
        $offer = $this->draftOffer($tender);
        $this->assertSame([0], $told());
        // Now others have to do something, and the right would change nothing.
        $this->switchTo('estimator')->post(route('offers.save', $offer->id), [...$this->priceForm($offer), 'action' => 'send'])->assertSessionHasNoErrors();
        $this->assertSame([], $told());
        $this->approveOffer($offer)->assertSessionHasNoErrors();
        $this->assertSame([], $told());

        // The one who gives the right reads beside it what it is needed for.
        $needed = 'Smeta mühəndisi smeta yükləmək və qiymət təklifi hazırlamaq üçün bu icazəni almalıdır.';
        $this->switchTo('director')->get(route('users.edit', $this->people['novice']))->assertOk()->assertSeeInOrder(['Alış qiymətlərini və mənfəəti görür', $needed, 'Səsli köməkçidən istifadə edir']);
        $this->switchTo('admin')->get(route('users.edit', $this->people['novice']))->assertOk()->assertDontSee($needed);
    }

    /** @return array<string, array<string>> the reminders that have not been read, by person */
    private function reminded(): array
    {
        return Notice::where('type', 'tender')->whereNull('read_at')->get()->groupBy(fn (Notice $notice) => array_search($notice->notifiable_id, array_map(fn ($user) => $user->id, $this->people), true))->map(fn ($some) => $some->pluck('data.text')->all())->all();
    }

    public function test_the_responsible_person_is_reminded_seven_three_one_and_no_days_before(): void
    {
        $tender = $this->tender(['due_on' => '2027-01-10']);
        $text = 'L-002 Anbar binası. Təklifin son tarixi: 10.01.2027';
        $days = ['2027-01-02' => false, '2027-01-03' => true, '2027-01-04' => false, '2027-01-06' => false, '2027-01-07' => true, '2027-01-08' => false, '2027-01-09' => true, '2027-01-10' => true, '2027-01-11' => false];
        foreach ($days as $day => $rings) {
            $this->travelTo("{$day} 08:00");
            $this->switchTo('estimator')->get(route('home'))->assertOk();
            $this->assertSame($rings ? ['estimator' => [$text]] : [], $this->reminded(), $day);
            $this->get(route('home'));
            // Opening the card is enough.
            $this->get(route('tenders.show', $tender->id))->assertOk();
            $this->assertSame([], $this->reminded());
        }
        $this->assertSame(1, Notice::where('type', 'tender')->count());

        // Handed in: there is nothing to remind of. The note was wrong: it is late.
        $offer = $this->offer($tender);
        $this->switchTo('manager')->post(route('offers.submit', $offer->id), ['submitted_on' => '2027-01-10'])->assertSessionHasNoErrors();
        $this->assertSame(0, Notice::where('type', 'tender')->count());
        $this->post(route('offers.takeback', $offer->id), ['reason' => 'Hələ verilməyib'])->assertSessionHasNoErrors();
        $this->assertSame(['estimator' => ['L-002 Anbar binası. Təklifin son tarixi keçib: 10.01.2027']], $this->reminded());
        $this->post(route('tenders.outcome', $tender->id), ['outcome' => 'declined', 'decided_on' => '2027-01-11', 'reason' => 'x'])->assertSessionHasNoErrors();
        $this->assertSame(0, Notice::where('type', 'tender')->count());
    }

    public function test_a_reminder_goes_to_whoever_answers_for_the_tender_now(): void
    {
        $tender = $this->tender(['due_on' => '2026-12-25']);
        $this->assertSame(['estimator'], array_keys($this->reminded()));
        $edit = route('tenders.edit', $tender->id);
        $save = fn (array $more) => $this->switchTo('manager')->put($edit, [...$this->tenderForm(['due_on' => '2026-12-25', ...$more]), 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $save(['responsible_id' => $this->people['director']->id]);
        $this->assertSame(['director'], array_keys($this->reminded()));
        $save(['due_on' => '2027-02-25']);
        $this->assertSame([], $this->reminded());
        $save(['due_on' => '2026-12-25']);
        $this->assertSame(['estimator'], array_keys($this->reminded()));
        // Whoever has read of it does not have to read the new name.
        $this->switchTo('estimator')->get(route('tenders.show', $tender->id));
        $save(['name' => 'Yeni anbar']);
        $this->assertSame([[], 'L-002 Yeni anbar. Təklifin son tarixi: 25.12.2026'], [$this->reminded(), Notice::where('type', 'tender')->sole()->data['text']]);
        // The estimator leaves the team, so the manager is the one to know.
        $tender->members()->detach($this->people['estimator']);
        $this->travelTo('2026-12-24 08:00');
        $this->switchTo('manager')->get(route('home'));
        $this->assertSame(['manager'], array_keys($this->reminded()));
    }

    public function test_a_card_saved_from_an_old_page_does_not_undo_what_a_colleague_has_written(): void
    {
        $tender = $this->tender();
        $edit = route('tenders.edit', $tender->id);
        $old = $this->switchTo('manager')->versionOf($edit);
        $this->switchTo('director')->put($edit, [...$this->tenderForm(['address' => 'Bakı, Nizami 5', 'due_on' => '2027-02-01']), 'version' => $this->versionOf($edit)])->assertSessionHasNoErrors();
        $this->switchTo('manager')->from($edit)->followingRedirects()->put($edit, [...$this->tenderForm(['name' => 'Köhnə səhifə']), 'version' => $old])->assertSee('Köhnə səhifə')->assertSee('Siz yazarkən başqa əməkdaş bu məlumatı dəyişib');
        $this->assertSame(['Anbar binası', 'Bakı, Nizami 5', '2027-02-01'], [$tender->refresh()->name, $tender->address, $tender->tender->due_on->format('Y-m-d')]);
        // The day alone is in the other table.
        $old = $this->versionOf($edit);
        $this->switchTo('director')->put($edit, [...$this->tenderForm(['address' => 'Bakı, Nizami 5', 'due_on' => '2027-02-09']), 'version' => $old])->assertSessionHasNoErrors();
        $this->switchTo('manager')->put($edit, [...$this->tenderForm(['address' => 'Bakı, Nizami 5', 'due_on' => '2027-02-01']), 'version' => $old])->assertSessionHasErrors('project');
        $this->assertSame('2027-02-09', $tender->tender()->sole()->due_on->format('Y-m-d'));
    }

    public function test_the_customers_page_shows_all_tenders_projects_and_contracts(): void
    {
        $customer = Customer::sole();
        $signed = $this->tender(['name' => 'Bağça']);
        $this->offer($signed);
        $this->contract($signed);
        $this->tender(['name' => 'Zavod', 'number' => '77']);
        $this->tender(['name' => 'Körpü']);
        $this->switchTo('manager')->get(route('customers'))->assertSee('2 layihə, 2 tender');
        $this->get(route('customers.edit', $customer->id))->assertOk()->assertSeeInOrder(['L-004', 'Körpü', 'L-003', 'Zavod', 'Tender № 77', 'L-002', 'Bağça', 'Müqavilə № M-15, 23.12.2026, '.azn('2200').' AZN', 'L-001', 'Müqavilə yazılmayıb']);
        // Somebody else's work stays out of it.
        $this->people['manager2'] = $this->person('manager2', [Role::Manager]);
        $this->switchTo('manager2')->get(route('customers.edit', $customer->id))->assertOk()->assertDontSee('Zavod')->assertDontSee('Bağça')->assertSee('Bu sifarişçi üçün hələ tender və ya layihə yoxdur.');
        // The list does not count what the page would not show.
        $this->get(route('customers'))->assertSee('0 layihə')->assertDontSee('tender</b>', false);
        $signed->members()->attach($this->people['manager2']);
        $this->get(route('customers'))->assertSee('1 layihə')->assertDontSee('tender</b>', false);
        $this->switchTo('director')->get(route('customers'))->assertSee('2 layihə, 2 tender');
    }

    public function test_a_staff_card_open_for_long_does_not_undo_what_others_have_done(): void
    {
        [$left, $kept] = [$this->makeProject('Köhnə'), $this->makeProject('Qalan')];
        $estimator = $this->people['estimator'];
        $estimator->memberProjects()->sync([$left->id, $kept->id]);
        $url = route('users.edit', $estimator);
        // What a browser sends: the ticks as they stand on the page.
        $page = $this->switchTo('admin')->get($url)->assertOk()->getContent();
        preg_match_all('/name="projects\[\]" value="(\d+)" checked/', $page, $ticked);
        preg_match('/<input type="hidden" name="had" value="([^"]*)">/', $page, $had);
        $form = ['full_name' => 'Yeni soyad', 'username' => $estimator->username, 'is_active' => 1, 'roles' => ['estimator'], 'had' => $had[1] ?? ''];
        $this->assertEqualsCanonicalizing([$left->id, $kept->id], array_map(intval(...), $ticked[1]));
        // Meanwhile there is a new tender with this person, and they were taken into one project and out of another.
        $tender = $this->tender();
        $this->project->members()->syncWithoutDetaching([$estimator->id]);
        $kept->members()->detach($estimator);
        // The admin takes away one tick and changes the name.
        $this->switchTo('admin')->put($url, [...$form, 'projects' => [$kept->id]])->assertSessionHasNoErrors();
        $this->assertSame('Yeni soyad', $estimator->refresh()->full_name);
        $this->assertEqualsCanonicalizing([$this->project->id, $tender->id], $estimator->memberProjects()->pluck('projects.id')->all());
        // A wrong name must not make the form forget what stood there at first.
        $this->from($url)->followingRedirects()->put($url, [...$form, 'full_name' => '', 'projects' => []])->assertSee('name="had" value="'.$form['had'].'"', false);
        // Nor does a spoilt page do any harm.
        foreach (['x', '1,', '99999999999999999999999'] as $spoilt) {
            $this->from($url)->put($url, [...$form, 'had' => $spoilt])->assertSessionHasErrors('had');
        }
        $this->assertSame(2, $estimator->memberProjects()->count());
    }

    /** The offer is due tomorrow. Whoever is there now hears of it at once and not with the first page of the next day. */
    public function test_the_manager_is_reminded_as_soon_as_the_responsible_person_is_switched_off(): void
    {
        $this->tender(['due_on' => '2026-12-24']);
        $this->assertSame(['estimator'], array_keys($this->reminded()));
        $person = $this->people['estimator'];
        $card = ['full_name' => $person->full_name, 'username' => $person->username, 'roles' => ['estimator'], 'can_view_costs' => 1, 'projects' => [$this->project->id], 'had' => (string) $this->project->id];
        $this->switchTo('director')->put(route('users.update', $person), $card)->assertSessionHasNoErrors();
        $this->assertFalse($person->fresh()->is_active);
        $this->assertSame(['manager'], array_keys($this->reminded()));
    }
}
