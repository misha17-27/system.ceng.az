<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Change;
use App\Models\DailyReport;
use App\Models\LogEntry;
use App\Models\Project;
use App\Support\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\BuildsProject;
use Tests\ChecksChanges;
use Tests\TestCase;

/** The customer's page: own project, percent, and only the files that the manager has opened by hand. */
class CabinetTest extends TestCase
{
    use BuildsProject, ChecksChanges, RefreshDatabase;

    /** Photos of an approved report. */
    private Attachment $photo;

    private Attachment $second;

    private DailyReport $report;

    /** Nothing of this may reach the customer: prices, the supplier, names of people, remarks. */
    private const SECRETS = ['29,31', '17,35', '6,47', '13,57', '2931', '1735', 'Metal MMC', 'Foreman', 'Manager', 'Usta Əli', 'Usta xəstədir', 'Sabah davam', 'Dam sızır', 'Açar anbardadır', 'Gizli foto', 'Hesabat', 'Tapşırıq', 'anbar', 'İnvoys', 'mənfəət', 'maya', 'Smeta'];

    /** The page without the one name that is meant for the customer: whom of the company to call. */
    private function inside(string $page): string
    {
        return str_replace('Əlaqələndirici şəxs: <strong>Manager</strong>', '', $page);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        $this->project->update(['address' => 'Bakı, Nizami 5', 'starts_on' => '2026-10-01', 'ends_on' => '2027-06-30']);
        $line = $this->line('14', '100', more: ['sale_price' => '29.31', 'purchase_price' => '17.35', 'labor_price' => '6.47']);
        $this->receive($this->ordered($line, '40', '13,57'), '40');
        $this->report = $this->report(more: ['work_date' => '2026-12-22', 'plan_tomorrow' => 'Sabah davam', 'lost_hours' => '2', 'idle_reason' => 'Usta xəstədir']);
        $this->fill($this->report, [[$line, '25']]);
        $this->post(route('reports.photos', $this->report->id), ['photos' => [$this->jpeg('Gizli foto 1.jpg', 9), $this->jpeg('Gizli foto 2.jpg', 10)]])->assertSessionHasNoErrors();
        [$this->photo, $this->second] = $this->report->attachments()->get()->all();
        $this->post(route('reports.send', $this->report->id));
        $this->switchTo('manager')->post(route('reports.back', $this->report->id), ['reason' => 'Dam sızır']);
        $this->switchTo('foreman')->post(route('reports.send', $this->report->id))->assertSessionHasNoErrors();
        $this->approve($this->report)->assertSessionHasNoErrors();
        $this->task(more: ['comment' => 'Açar anbardadır']);
    }

    private function jpeg(string $name, int $side): UploadedFile
    {
        ob_start();
        imagejpeg(imagecreatetruecolor($side, $side));

        return $this->upload($name, ob_get_clean());
    }

    /** With the page as it is at this moment. @param array<Attachment> $shown @param array<Attachment> $open */
    private function choose(array $shown, array $open, ?Project $project = null)
    {
        return $this->switchTo('manager')->post(route('cabinet.photos', ($project ?? $this->project)->id), [
            'shown' => collect($shown)->mapWithKeys(fn (Attachment $file) => [$file->id => (int) $file->fresh()->visible_to_customer])->all(),
            'ticked' => array_map(fn (Attachment $file) => $file->id, $open),
        ]);
    }

    /** The page with photos as it stands, with other ticks: what the browser sends when the button is pressed. @param ?array<Attachment> $ticked */
    private function photoForm(?array $ticked = null): array
    {
        $page = $this->get(route('cabinet.files', $this->project->id))->assertOk()->getContent();
        $this->assertSame(1, preg_match('/<form[^>]+'.preg_quote(route('cabinet.photos', $this->project->id), '/').'".*?<\/form>/s', $page, $form));
        preg_match_all('/<input type="hidden" name="shown\[(\d+)\]" value="([01])">/', $form[0], $shown);
        preg_match_all('/<input type="checkbox" name="ticked\[\]" value="(\d+)"[^>]* checked/', $form[0], $checked);

        return ['shown' => array_combine($shown[1], $shown[2]), 'ticked' => $ticked === null ? $checked[1] : array_map(fn (Attachment $file) => $file->id, $ticked)];
    }

    public function test_an_old_page_does_not_undo_what_a_colleague_has_chosen(): void
    {
        $this->people['manager2'] = $this->person('manager2', [Role::Manager]);
        $this->project->members()->attach($this->people['manager2']);
        $save = fn (string $who, array $form) => $this->switchTo($who)->from(route('cabinet.files', $this->project->id))->post(route('cabinet.photos', $this->project->id), $form)->assertRedirect(route('cabinet.files', $this->project->id).'#fotolar');
        $seen = fn () => [$this->photo->fresh()->visible_to_customer, $this->second->fresh()->visible_to_customer];

        $this->choose([$this->photo, $this->second], [$this->photo]);
        $old = $this->switchTo('manager')->photoForm();
        $this->assertSame([[$this->photo->id => '1', $this->second->id => '0'], [(string) $this->photo->id]], [$old['shown'], $old['ticked']]);
        // A colleague closes the first photo and opens the second one. The old page is saved as it stands.
        $save('manager2', $this->switchTo('manager2')->photoForm([$this->second]))->assertSessionHas('success', 'Sifarişçi üçün 1 foto açıldı, 1 foto bağlandı.');
        $this->assertSame([false, true], $seen());
        $warning = 'Heç nə dəyişmədi. Bu arada başqa əməkdaş 2 fotonu açıb və ya bağlayıb, onun seçimi saxlanıldı. Siyahını yoxlayın.';
        $this->assertSaidIn('fotolar', $warning, $save('manager', $old)->assertSessionMissing('success')->assertSessionHas('warning', $warning));
        $this->assertSame([false, true], $seen(), 'the customer sees a photo that a colleague has closed');
        $this->switchTo('customer')->get(route('files.show', $this->photo->id))->assertNotFound();

        // What the person has really changed on the old page is done.
        $old = $this->switchTo('manager')->photoForm([$this->photo, $this->second]);
        $save('manager2', $this->switchTo('manager2')->photoForm([]));
        $save('manager', $old)->assertSessionHas('warning', 'Sifarişçi üçün 1 foto açıldı. Bu arada başqa əməkdaş 1 fotonu açıb və ya bağlayıb, onun seçimi saxlanıldı. Siyahını yoxlayın.');
        $this->assertSame([true, false], $seen());
        // Both have wished for the same: there is nothing to warn about.
        $old = $this->switchTo('manager')->photoForm([]);
        $save('manager2', $this->switchTo('manager2')->photoForm([]));
        $save('manager', $old)->assertSessionHas('success', 'Heç nə dəyişmədi.')->assertSessionMissing('warning');
        $this->assertSame([false, false], $seen());
    }

    private function document(string $name = 'Müqavilə.pdf', string $content = "%PDF-1.4\nmüqavilə"): Attachment
    {
        $this->switchTo('manager')->post(route('cabinet.upload', $this->project->id), ['file' => $this->upload($name, $content)])->assertSessionHasNoErrors();

        return $this->project->attachments()->first();
    }

    public function test_everything_is_closed_until_the_manager_opens_it(): void
    {
        $document = $this->document();
        $files = [route('files.show', $this->photo->id), route('files.show', $this->second->id), route('files.show', $document->id)];
        $this->switchTo('customer')->get(route('cabinet'))->assertOk()->assertSee('Hələ foto yoxdur')->assertSee('Hələ sənəd yoxdur')->assertDontSee('Müqavilə');
        foreach ($files as $file) {
            $this->get($file)->assertNotFound();
            $this->get("{$file}/kicik")->assertNotFound();
        }

        $this->choose([$this->photo, $this->second], [$this->photo])->assertSessionHas('success', 'Sifarişçi üçün 1 foto açıldı.');
        $this->post(route('cabinet.open', [$this->project->id, $document->id]), ['open' => 1])->assertSessionHasNoErrors();
        $page = $this->switchTo('customer')->get(route('cabinet'))->assertOk();
        $page->assertSee($files[0])->assertDontSee($files[1])->assertSee($files[2])->assertSee('Müqavilə.pdf')->assertSee('22.12.2026, Bina B01');
        $response = $this->get($files[0])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        // The name was given on the site.
        $this->assertStringContainsString("foto-{$this->photo->id}.jpg", $response->headers->get('Content-Disposition'));
        $this->assertStringNotContainsString('Gizli', $response->headers->get('Content-Disposition'));
        // The browser of a colleague keeps the small copy under the real name, and the customer may sit down at it.
        $mark = $this->switchTo('manager')->get(route('files.tile', $this->photo->id))->assertOk()->headers->get('ETag');
        $tile = $this->switchTo('customer')->get(route('files.tile', $this->photo->id), ['If-None-Match' => $mark])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString("foto-{$this->photo->id}.jpg", $tile->headers->get('Content-Disposition'));
        $page->assertSee('src="'.route('files.tile', $this->photo->id).'"', false);
        $this->get($files[1])->assertNotFound();
        $this->get(route('files.tile', $this->second->id))->assertNotFound();
        $this->get($files[2])->assertOk();
        // A paper has no small copy.
        $this->get(route('files.tile', $document->id))->assertNotFound();

        // And closed again.
        $this->choose([$this->photo, $this->second], [$this->second])->assertSessionHas('success', 'Sifarişçi üçün 1 foto açıldı, 1 foto bağlandı.');
        $this->post(route('cabinet.open', [$this->project->id, $document->id]), ['open' => 0]);
        $this->switchTo('customer')->get($files[0])->assertNotFound();
        $this->get($files[1])->assertOk();
        $this->get($files[2])->assertNotFound();
        $this->assertSame(3, LogEntry::where('text', 'like', 'Sifarişçi üçün fotolar%')->count() + LogEntry::where('text', 'like', 'Sənəd sifarişçi üçün açıldı%')->count());
    }

    public function test_the_customer_sees_the_project_and_nothing_of_the_work_inside(): void
    {
        $this->choose([$this->photo, $this->second], [$this->photo]);
        $this->switchTo('customer');
        foreach ([route('home'), route('cabinet'), route('cabinet.show', $this->project->id), route('projects.show', $this->project->id)] as $url) {
            $page = $this->get($url)->assertOk();
            foreach (['Məktəb', 'L-001', 'Bakı, Nizami 5', 'İcrada', '01.10.2026', '30.06.2027', '25%', 'Foto: 22.12.2026, Bina B01'] as $text) {
                $page->assertSee($text);
            }
            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsStringIgnoringCase($secret, $this->inside($page->getContent()), $url);
            }
        }
    }

    public function test_nothing_else_opens_for_the_customer(): void
    {
        $id = $this->project->id;
        $this->switchTo('customer');
        foreach ([
            'tasks', 'control', 'panel', 'purchases', 'suppliers', 'invoices', 'payments', 'expenses', 'cash', 'customers', 'users', 'journal',
        ] as $name) {
            $this->get(route($name))->assertForbidden();
        }
        foreach (['requests', 'stock', 'reports', 'cabinet.files', 'tasks.create', 'projects.edit'] as $name) {
            $this->get(route($name, $id))->assertForbidden();
        }
        $this->get(route('reports.show', $this->report->id))->assertForbidden();
        foreach (['cabinet.photos', 'cabinet.upload'] as $name) {
            $this->post(route($name, $id))->assertForbidden();
        }
    }

    public function test_a_customer_sees_only_own_projects(): void
    {
        $this->choose([$this->photo], [$this->photo]);
        $document = $this->document();
        $this->post(route('cabinet.open', [$this->project->id, $document->id]), ['open' => 1]);
        $other = $this->makeProject('Bağça');
        $stranger = $this->person('stranger', [Role::Customer]);
        $this->switchTo($stranger)->get(route('home'))->assertOk()->assertSee('Hələ layihə yoxdur')->assertDontSee('Məktəb');
        $other->members()->attach($stranger);
        foreach ([route('home'), route('cabinet')] as $url) {
            $this->get($url)->assertOk()->assertSee('Bağça')->assertDontSee('Məktəb');
        }
        foreach ([route('cabinet.show', $this->project->id), route('projects.show', $this->project->id), route('files.show', $this->photo->id), route('files.show', $document->id)] as $url) {
            $this->get($url)->assertNotFound();
        }
        // With two projects there is a list first.
        $this->project->members()->attach($stranger);
        $this->get(route('home'))->assertSeeInOrder(['Layihələr', 'Bağça', 'Məktəb'])->assertSee(route('cabinet.show', $other->id))->assertDontSee('İcra faizi')->assertDontSee('Smeta');
        $this->get(route('files.show', $this->photo->id))->assertOk();
    }

    public function test_only_photos_of_approved_reports_of_this_project_can_be_opened(): void
    {
        $draft = $this->report(more: ['work_date' => '2026-12-23']);
        $this->post(route('reports.photos', $draft->id), ['photos' => [$this->jpeg('c.jpg', 11)]])->assertSessionHasNoErrors();
        $unseen = $draft->attachments()->sole();
        $this->switchTo('manager')->get(route('cabinet.files', $this->project->id))->assertSee(route('files.show', $this->photo->id))->assertDontSee(route('files.show', $unseen->id).'"', false);
        $this->choose([$unseen], [$unseen])->assertSessionHas('success', 'Heç nə dəyişmədi.');
        $other = $this->makeProject('Bağça');
        $other->members()->attach($this->people['manager']);
        $this->choose([$this->photo], [$this->photo], $other)->assertSessionHas('success', 'Heç nə dəyişmədi.');
        // Opened by hand in the database, it would still not come out before the report is approved.
        $unseen->forceFill(['visible_to_customer' => true])->save();
        $this->switchTo('customer')->get(route('files.show', $unseen->id))->assertNotFound();
        $this->get(route('cabinet'))->assertDontSee(route('files.show', $unseen->id).'"', false);
        // A photo that was not on the page keeps its state.
        $this->choose([$this->photo, $this->second], [$this->photo, $this->second]);
        $this->choose([$this->photo], []);
        $this->assertSame([false, true], [$this->photo->fresh()->visible_to_customer, $this->second->fresh()->visible_to_customer]);
        $this->post(route('cabinet.photos', $this->project->id), ['shown' => ['x']])->assertSessionHasErrors('shown.0');
        $this->post(route('cabinet.photos', $this->project->id), ['shown' => ['x' => 1], 'ticked' => [$this->photo->id]])->assertSessionHas('success', 'Heç nə dəyişmədi.');
        $this->assertFalse($this->photo->fresh()->visible_to_customer);
    }

    public function test_papers_with_prices_never_get_into_the_cabinet(): void
    {
        $line = $this->report->works()->sole()->line;
        $invoice = $this->invoice([[$line, '40', '13.57']]);
        $paper = $invoice->attachments()->sole();
        $paper->forceFill(['visible_to_customer' => true])->save();
        $this->choose([$paper], [$paper])->assertSessionHas('success', 'Heç nə dəyişmədi.');
        $this->post(route('cabinet.open', [$this->project->id, $paper->id]), ['open' => 1])->assertNotFound();
        $this->delete(route('cabinet.drop', [$this->project->id, $paper->id]));
        $this->assertModelExists($paper);
        $this->switchTo('customer')->get(route('files.show', $paper->id))->assertNotFound();
        $this->get(route('cabinet'))->assertDontSee(route('files.show', $paper->id).'"', false);
    }

    public function test_documents_are_checked_kept_once_and_deleted_with_their_file(): void
    {
        $this->switchTo('manager');
        $url = route('cabinet.upload', $this->project->id);
        $this->post($url, [])->assertSessionHasErrors(['file' => 'Fayl seçin.']);
        $this->post($url, ['file' => $this->upload('plan.pdf', '<html><script>alert(1)</script></html>')])->assertSessionHasErrors('file');
        $this->assertSame(0, $this->project->attachments()->count());
        $document = $this->document();
        $this->post($url, ['file' => $this->upload('Müqavilə.pdf', "%PDF-1.4\nmüqavilə")])->assertSessionHas('warning', 'Bu sənəd artıq əlavə edilib.');
        $this->assertSame([1, false], [$this->project->attachments()->count(), $document->visible_to_customer]);
        Storage::disk('local')->assertExists($document->path);
        $this->get(route('cabinet.files', $this->project->id))->assertSee('Müqavilə.pdf')->assertSee('Sifarişçiyə aç');
        $this->delete(route('cabinet.drop', [$this->project->id, $document->id]))->assertSessionHas('success', 'Sənəd silindi.');
        // A second press is no mistake.
        $this->delete(route('cabinet.drop', [$this->project->id, $document->id]))->assertSessionHas('success', 'Sənəd silindi.');
        Storage::disk('local')->assertMissing($document->path);
        $this->assertSame(1, LogEntry::where('text', 'Layihənin sənədi silindi: Müqavilə.pdf')->count());
    }

    public function test_the_director_looks_and_the_manager_manages(): void
    {
        $document = $this->document();
        $id = $this->project->id;
        $this->get(route('cabinet.show', $id))->assertSee('Sifarişçi bu səhifəni belə görür.')->assertSee('Foto və sənədləri seç')->assertDontSee('Müqavilə.pdf');
        $this->switchTo('director')->get(route('cabinet.files', $id))->assertOk()->assertSee('Müqavilə.pdf')->assertDontSee('Seçimi yadda saxla')->assertDontSee('Sənədi əlavə et')->assertDontSee('Sifarişçiyə aç');
        $this->get(route('files.show', $document->id))->assertOk();
        foreach ([['post', route('cabinet.photos', $id)], ['post', route('cabinet.upload', $id)], ['post', route('cabinet.open', [$id, $document->id])], ['delete', route('cabinet.drop', [$id, $document->id])]] as [$method, $url]) {
            $this->{$method}($url)->assertForbidden();
        }
        foreach (['estimator', 'foreman', 'buyer', 'storekeeper', 'finance', 'admin'] as $who) {
            $this->switchTo($who)->get(route('cabinet.show', $id))->assertForbidden();
            $this->get(route('cabinet.files', $id))->assertForbidden();
            $this->get(route('files.show', $document->id))->assertNotFound();
        }
    }

    public function test_the_orange_button_is_only_for_whoever_chooses_the_photos(): void
    {
        $button = function (string $who): array {
            $page = $this->switchTo($who)->get(route('cabinet.show', $this->project->id))->assertOk()->getContent();

            return preg_match('/<a class="btn( quiet)?\s?" href="'.preg_quote(route('cabinet.files', $this->project->id), '/').'">([^<]+)</', $page, $found) ? [$found[1] === '', $found[2]] : [];
        };
        $this->assertSame([[true, 'Foto və sənədləri seç'], [false, 'Foto və sənədlərə bax'], []], array_map($button, ['manager', 'director', 'customer']));
        $this->switchTo('manager')->get(route('cabinet.files', $this->project->id))->assertSee('Hələ sənəd yoxdur. Müqavilə, cizgi və ya icazəni aşağıda əlavə edin.');
        // In a project that is over nobody chooses any more.
        $this->project->update(['status' => 'closed']);
        $this->assertSame([[false, 'Foto və sənədlərə bax'], [false, 'Foto və sənədlərə bax']], array_map($button, ['manager', 'director']));
    }

    /** The customer reads what counts now. Of a report that was corrected neither the text nor the photos stay open, and whoever approves the new one is told so. */
    public function test_a_correction_closes_the_photos_of_the_old_report(): void
    {
        $this->choose([$this->photo, $this->second], [$this->photo]);
        $this->switchTo('foreman')->post(route('reports.correct', $this->report->id), ['reason' => '20 olub'])->assertSessionHasNoErrors();
        $correction = DailyReport::where('corrects_id', $this->report->id)->sole();
        $this->post(route('reports.photos', $correction->id), ['photos' => [$this->jpeg('Yeni.jpg', 11)]])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $correction->id))->assertSessionHasNoErrors();
        $listed = function (): array {
            preg_match_all('/name="ticked\[\]" value="(\d+)"/', $this->switchTo('manager')->get(route('cabinet.files', $this->project->id))->assertOk()->getContent(), $photos);

            return array_map(intval(...), $photos[1]);
        };
        // Until the correction is approved, the old report counts.
        $this->assertSame([$this->photo->id, $this->second->id], $listed());
        $this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertOk()->assertSee(route('files.show', $this->photo->id));
        $this->get(route('files.show', $this->photo->id))->assertOk();
        $this->approve($correction)->assertSessionHas('warning', 'Köhnə hesabatın 1 fotosu sifarişçi üçün bağlandı. Lazımdırsa, onları yeni hesabata əlavə edin.');
        $new = $correction->attachments()->sole();
        $this->assertSame([$new->id], $listed());
        $this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertOk()->assertDontSee(route('files.show', $this->photo->id))->assertDontSee(route('files.show', $new->id))->assertDontSee('düzəldilib');
        $this->get(route('files.show', $this->photo->id))->assertNotFound();
        // Whoever works here goes on reading the old report with its photos.
        $this->switchTo('manager')->get(route('files.show', $this->photo->id))->assertOk();
    }

    public function test_the_cabinet_of_a_closed_project_stays_as_it_was(): void
    {
        $this->choose([$this->photo], [$this->photo]);
        $document = $this->document();
        $this->project->update(['status' => 'closed']);
        $this->switchTo('customer')->get(route('cabinet'))->assertOk()->assertSee('Bağlanıb')->assertSee(route('files.show', $this->photo->id));
        $this->get(route('files.show', $this->photo->id))->assertOk();
        $id = $this->project->id;
        $this->switchTo('manager')->get(route('cabinet.files', $id))->assertOk()->assertDontSee('Seçimi yadda saxla')->assertDontSee('Sənədi əlavə et');
        $this->choose([$this->photo], [])->assertRedirect(route('projects.show', $id));
        $this->post(route('cabinet.open', [$id, $document->id]), ['open' => 1])->assertRedirect(route('projects.show', $id));
        $this->delete(route('cabinet.drop', [$id, $document->id]))->assertRedirect(route('projects.show', $id));
        $this->assertSame([true, false], [$this->photo->fresh()->visible_to_customer, $document->fresh()->visible_to_customer]);
    }

    public function test_a_customer_with_a_working_role_keeps_the_usual_pages(): void
    {
        $both = $this->person('both', [Role::Customer, Role::Estimator]);
        $this->project->members()->attach($both);
        $this->switchTo($both)->get(route('home'))->assertOk()->assertSee(route('projects.show', $this->project->id));
        $this->get(route('projects.show', $this->project->id))->assertOk()->assertSee('Sifarişçinin kabineti');
        $this->get(route('cabinet.show', $this->project->id))->assertOk()->assertDontSee('Foto və sənədləri seç');
    }

    /** A picture with one more part at its head, as cameras and programs write them. */
    private function pictureWith(string $part, string $begins = "http://ns.adobe.com/xap/1.0/\0"): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(60, 40));

        return substr_replace(ob_get_clean(), "\xFF\xE1".pack('n', strlen($begins.$part) + 2).$begins.$part, 2, 0);
    }

    /** What a DJI drone and what Lightroom write as a text (XMP), besides the numbers in the EXIF part. */
    public static function texts(): array
    {
        $around = fn (string $what) => '<x:xmpmeta xmlns:x="adobe:ns:meta/"><rdf:RDF xmlns:rdf="http://www.w3.org/1999/02/22-rdf-syntax-ns#">'.$what.'</rdf:RDF></x:xmpmeta>';

        return [
            'drone' => [$around('<rdf:Description rdf:about="DJI Meta Data" xmlns:tiff="http://ns.adobe.com/tiff/1.0/" xmlns:drone-dji="http://www.dji.com/drone-dji/1.0/" tiff:Model="FC3582" drone-dji:GpsLatitude="+40.4093055" drone-dji:GpsLongitude="+49.8670916" drone-dji:RelativeAltitude="+52.10"/>'), ['40.4093055', '49.8670916'], 'FC3582'],
            'program' => [$around('<rdf:Description rdf:about="" xmlns:exif="http://ns.adobe.com/exif/1.0/" xmlns:xmp="http://ns.adobe.com/xap/1.0/"><exif:GPSLatitude>40,24.5583N</exif:GPSLatitude><exif:GPSLongitude>49,52.0255E</exif:GPSLongitude><xmp:CreatorTool>Lightroom</xmp:CreatorTool></rdf:Description>'), ['40,24.5583N', '49,52.0255E'], 'Lightroom'],
        ];
    }

    #[DataProvider('texts')]
    public function test_a_picture_does_not_tell_the_customer_where_it_was_taken_in_words_either(string $text, array $place, string $rest): void
    {
        $photo = $this->pictureWith($text);
        $this->switchTo('manager')->post(route('cabinet.upload', $this->project->id), ['file' => $this->upload('Sahə.jpg', $photo)])->assertSessionHas('success');
        $file = $this->project->attachments()->sole();
        $this->post(route('cabinet.open', [$this->project->id, $file->id]), ['open' => '1'])->assertSessionHasNoErrors();
        $seen = $this->switchTo('customer')->get(route('files.show', $file->id))->assertOk()->streamedContent();
        foreach ($place as $number) {
            $this->assertFalse(str_contains($seen, $number), "The customer reads in the picture where it was taken: {$number}");
        }
        // Nothing else is touched, and by its length a file that is sent twice is known.
        $this->assertTrue(str_contains($seen, $rest));
        $this->assertSame([strlen($photo), 60, 40], [strlen($seen), ...array_slice(getimagesizefromstring($seen), 0, 2)]);
    }

    /**
     * Of a change of the contract the customer gets the sheet that was sent, and nothing else: no cost, no opinion, no surplus, not what is done already, no reason of a return, no request that was not sent and no file that was not ticked.
     * Whatever becomes of it later, that stays so.
     */
    public function test_of_a_change_only_the_sheet_reaches_the_customer(): void
    {
        $tiles = $this->line('2', '500', more: ['name' => 'Kafel', 'sale_price' => '25', 'purchase_price' => '17.35', 'labor_price' => '6.47']);
        $this->ordered($tiles, '500', '13,57');
        $this->signed();
        $this->mayAgree('customer');
        $change = $this->changeRow($this->changeAsked(['what' => 'Dəhlizdə kafel azalır', 'asked_by' => 'site', 'done_quantity' => '7,77', 'done_unit' => 'm²', 'files' => [$this->picture('Gizli olcu.jpg'), $this->upload('Gizli hesab.pdf', self::PDF), $this->upload('Metal MMC razilasma.pdf', self::PDF.'2')]]), $tiles, '-40');
        $this->changesBy('estimator')->setSurplus($change, $this->people['estimator'], 'Gizli: qalıq Körpüyə gedir');
        $this->changeForwarded($change, 'Gizli rəy: sərf edir');
        [$photo, $hidden, $paper] = $change->attachments()->get()->all();
        $sheet = $this->changeSent($change, [$photo->id, $paper->id]);
        // Among us all of it is known.
        $ours = $this->said($this->switchTo('director')->get(route('changes.show', $change->id))->assertOk());
        foreach (['Gizli rəy: sərf edir', 'Gizli hesab.pdf', '-952,80'] as $text) {
            $this->assertStringContainsString($text, $ours);
        }
        // Another one is still counted, and nobody of the customer knows of it.
        $unsent = $this->changeRow($this->changeAsked(['what' => 'Gizli sorğu']), $tiles, '15');
        $seen = '';
        $look = function (Change $change) use (&$seen): void {
            $this->switchTo('customer');
            foreach ([route('home'), route('cabinet'), route('cabinet.show', $this->project->id), route('notices'), ...$change->answers()->whereNotNull('sent_at')->pluck('id')->map(fn (int $id) => route('cabinet.change', [$this->project->id, $id]))] as $url) {
                $seen .= $this->get($url)->assertOk()->getContent();
            }
        };
        $look($change);
        $this->assertStringContainsString('-40 m² 25,00 -1 000,00', $this->said($seen));
        // The files have no names of ours, and the one without a tick does not exist.
        foreach ([[$photo, "foto-{$photo->id}.jpg"], [$paper, "sened-{$paper->id}.pdf"]] as [$file, $name]) {
            $this->assertStringContainsString($name, $this->get(route('files.show', $file->id))->assertOk()->headers->get('Content-Disposition'));
        }
        foreach ([$hidden, ...$unsent->attachments()->get()] as $file) {
            $this->get(route('files.show', $file->id))->assertNotFound();
            $this->get(route('files.tile', $file->id))->assertNotFound();
        }
        $this->get(route('cabinet.change', [$this->project->id, $sheet->id + 1000]))->assertNotFound();

        $this->changesBy('manager')->giveBack($change->refresh(), $this->people['manager'], 'Gizli səbəb: 13,57 idi');
        $look($change);
        $this->changeAnswered($this->changeSent($this->changeForwarded($change->refresh(), 'Gizli rəy: sərf edir')), 'no', 'Bir də baxın');
        $look($change);
        $this->changeOnPaper($change->refresh());
        $look($change);
        $this->pressApprove($change)->assertSessionHas('success');
        $look($change);
        // Refused by the company and taken back by it: why, is said only here.
        foreach (['refuse' => 'director', 'withdraw' => 'manager'] as $what => $who) {
            $other = $this->changeForwarded($this->changeRow($this->changeAsked(['what' => 'Pilləkən kafeli']), $tiles, '5'));
            $sent = $this->changeSent($other);
            $what === 'refuse' && $this->changeAnswered($sent);
            $this->changesBy($who)->{$what}($other->refresh(), $this->people[$who], 'Gizli səbəb: sərf etmir');
            $look($other);
        }
        // They are told what has become of it, and by whom, but not what the company thinks.
        $this->assertStringContainsString('Şirkət bu dəyişikliyi geri götürüb. Müqavilə dəyişmir, cavab lazım deyil.', $this->said($seen));
        // The one sentence about the estimate that is meant for them: why the percent is another one than the day before.
        $seen = preg_replace('/Smeta dəyişib: dəyişiklik № \d+, [\d.]{10}/u', '', $seen);
        foreach ([...self::SECRETS, 'Gizli', '23,82', '952,80', '542,80', '7,77', 'Artıq', 'razilasma', 'imzali.pdf', route('files.show', $hidden->id).'"', 'zəng edin'] as $secret) {
            $this->assertStringNotContainsStringIgnoringCase($secret, $this->inside($seen));
        }
    }
}
