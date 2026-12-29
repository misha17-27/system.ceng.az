<?php

namespace Tests\Feature;

use App\Models\Attachment;
use App\Models\Estimate;
use App\Models\ImportDraft;
use App\Support\Files;
use App\Support\Photo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\BuildsProject;
use Tests\MakesWorkbook;
use Tests\TestCase;

/** Where the files lie, and that they and the database do not come apart. */
class FilesTest extends TestCase
{
    use BuildsProject, MakesWorkbook, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    private function paper(string $name = 'Sənəd.pdf'): UploadedFile
    {
        return $this->upload($name, self::PDF.$name);
    }

    /** What the disk holds, without the small copies. @return list<string> */
    private function files(string $folder = ''): array
    {
        return array_values(array_filter(Storage::disk('local')->allFiles($folder), fn (string $path) => ! str_starts_with($path, 'tiles/')));
    }

    public function test_files_lie_by_project_kind_and_month(): void
    {
        $item = $this->line('1', '100');
        $this->post(route('receipts.attach', $this->startReceipt($this->ordered($item, '10'))->id), ['photo' => $this->picture()])->assertSessionHasNoErrors();
        $this->ask($item, '5', ['photo' => $this->picture(), 'excess_reason' => 'Ehtiyat']);
        $this->post(route('reports.photos', $this->report()->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $this->invoice([[$item, '1', '10']], ['file' => $this->paper()], post: false);
        $this->spend('60', ['photo' => $this->picture()]);
        $this->switchTo('manager')->post(route('cabinet.upload', $this->project->id), ['file' => $this->paper()])->assertSessionHasNoErrors();
        $this->drawing();
        $this->post(route('visits.photos', $this->visit()->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $this->post(route('preparations.attach', $this->preparation()->id), ['files' => [$this->paper()]])->assertSessionHasNoErrors();
        $tender = $this->tender();
        $this->post(route('tenders.attach', $tender->id), ['files' => [$this->paper()]])->assertSessionHasNoErrors();
        $this->offer($tender);
        $this->contract($tender, ['file' => $this->paper()]);

        $this->assertSame(['L-001', 'L-002'], [$this->project->code, $tender->code]);
        $files = Attachment::orderBy('id')->get();
        $this->assertSame([
            'L-001/receipt', 'L-001/request_line', 'L-001/report', 'umumi/invoice', 'L-001/expense', 'L-001/project',
            'L-001/drawing', 'L-001/visit', 'L-001/preparation', 'L-002/tender', 'L-002/contract',
        ], $files->map(fn (Attachment $file) => preg_replace('#^attachments/(.*)/'.now()->format('Y-m').'/[A-Za-z0-9]{40}\.(jpg|pdf)$#', '$1', $file->path))->all());
        $this->assertEqualsCanonicalizing($files->pluck('path')->all(), $this->files());
        // The browser keeps nothing but the small copies of photos, see ReportsTest.
        $this->assertSame('no-store, private', $this->switchTo('finance')->get(route('files.show', $files[3]->id))->assertOk()->headers->get('Cache-Control'));
    }

    public function test_an_estimate_lies_with_its_project_and_its_draft_goes(): void
    {
        $this->switchTo('director')->post(route('estimates.upload', $this->project->id), ['file' => $this->workbook([[1, 'B01', 'Fasad', 'Fasad paneli', null, 'Material', 'm²', 10, 20, 12, 0]], 'S-7')])->assertSessionHasNoErrors();
        $draft = ImportDraft::sole();
        $this->assertMatchesRegularExpression('#^drafts/[A-Za-z0-9]{40}\.xlsx$#', $draft->file);
        $this->assertSame([$draft->file], $this->files());
        $this->post(route('estimates.store', $draft->id), ['number' => 'S-7', 'vat' => 'ƏDV-siz', 'form_key' => $this->key()])->assertSessionHasNoErrors();
        $file = Estimate::where('number', 'S-7')->sole()->file;
        $this->assertSame(['estimates/L-001/'.basename($draft->file), [$file]], [$file, $this->files()]);
    }

    public function test_an_operation_that_fails_leaves_the_files_as_they_were(): void
    {
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture('a.jpg'), $this->picture('b.jpg')]])->assertSessionHasNoErrors();
        [$photo] = $report->attachments()->orderBy('id')->get()->all();
        $this->get(route('files.tile', $photo->id))->assertOk();
        $before = Storage::disk('local')->allFiles();
        $this->assertCount(3, $before);
        $add = fn (string $name) => Attachment::keepPhoto("photo {$name}", $name, $report, $this->people['foreman']);
        $failing = function (callable $work): void {
            try {
                DB::transaction(function () use ($work) {
                    $work();
                    throw new RuntimeException('x');
                });
                $this->fail('It should have failed.');
            } catch (RuntimeException $wrong) {
                $this->assertSame('x', $wrong->getMessage());
            }
        };
        $failing(function () use ($photo, $add) {
            Attachment::findOrFail($photo->id)->delete();
            $add('c.jpg');
            // Even if an inner part of it had been finished.
            DB::transaction(fn () => $add('d.jpg'));
            Files::copy($photo->path, 'estimates/L-001/x.xlsx');
        });
        $this->assertSame([$before, 2], [Storage::disk('local')->allFiles(), Attachment::count()]);
        // Only a part of it fails: what that part brought goes, and the rest stays.
        DB::transaction(function () use ($failing, $add) {
            $add('e.jpg');
            $failing(fn () => $add('f.jpg'));
        });
        $this->assertSame(['a.jpg', 'b.jpg', 'e.jpg'], Attachment::orderBy('id')->pluck('original_name')->all());
        $this->assertEqualsCanonicalizing(Attachment::pluck('path')->all(), $this->files());
        // It is deleted for good, and the small copy with it.
        Attachment::findOrFail($photo->id)->delete();
        $this->assertCount(2, Storage::disk('local')->allFiles());
    }

    /** The file is written before the row that knows it. */
    public function test_a_file_does_not_stay_without_its_row(): void
    {
        $item = $this->line('1', '100');
        $receipt = $this->startReceipt($this->ordered($item, '10'));
        $invoice = $this->invoice([[$item, '1', '10']], ['file' => $this->paper('Bir.pdf')], post: false);
        $before = $this->files();
        foreach ([Attachment::class, ImportDraft::class] as $kind) {
            $kind::creating(fn () => throw new RuntimeException('The row could not be written.'));
        }
        $this->switchTo('storekeeper')->post(route('receipts.attach', $receipt->id), ['photo' => $this->picture()])->assertServerError();
        $this->switchTo('finance')->put(route('invoices.edit', $invoice->id), $this->invoiceForm('10', ['file' => $this->paper('Iki.pdf')]))->assertServerError();
        $this->switchTo('director')->post(route('estimates.upload', $this->project->id), ['file' => $this->workbook([[1, 'B01', 'Fasad', 'Fasad paneli', null, 'Material', 'm²', 10, 20, 12, 0]], 'S-7')])->assertServerError();
        $this->assertSame($before, $this->files());
    }

    public function test_nothing_is_saved_without_its_file(): void
    {
        // The disk is full or broken: here a file lies where the folder of the project should be.
        Storage::disk('local')->put('attachments/L-001', '');
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertServerError();
        $this->switchTo('manager')->post(route('cabinet.upload', $this->project->id), ['file' => $this->paper()])->assertServerError();
        $this->assertSame([0, ['attachments/L-001']], [Attachment::count(), $this->files()]);
        // It broke off in the middle, and the disk only says no.
        $disk = Storage::disk('local');
        Storage::set('local', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends \Illuminate\Filesystem\FilesystemAdapter
        {
            public function put($path, $contents, $options = [])
            {
                return false;
            }
        });
        $this->switchTo('foreman')->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertServerError();
        $this->assertSame(0, Attachment::count());
    }

    public function test_an_album_opens_even_if_small_copies_cannot_be_written(): void
    {
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $photo = $report->attachments()->sole();
        Storage::disk('local')->put('tiles', '');
        $this->assertSame(Storage::disk('local')->get($photo->path), $this->get(route('files.tile', $photo->id))->assertOk()->streamedContent());
        $this->assertEqualsCanonicalizing([$photo->path, 'tiles'], $this->files());
    }

    public function test_a_file_that_is_gone_from_the_disk_is_reported(): void
    {
        Exceptions::fake();
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $photo = $report->attachments()->sole();
        $this->get(route('files.show', $photo->id))->assertOk();
        Exceptions::assertNothingReported();
        Storage::disk('local')->delete($photo->path);
        $this->get(route('files.show', $photo->id))->assertNotFound();
        Exceptions::assertReported(fn (RuntimeException $wrong) => str_contains($wrong->getMessage(), $photo->path));
        // The Excel file of an estimate is no better: nobody has ever put this one there.
        $estimate = $this->line('1', '100')->estimate;
        $this->switchTo('director')->get(route('estimates.file', $estimate->id))->assertNotFound();
        Exceptions::assertReported(fn (RuntimeException $wrong) => str_contains($wrong->getMessage(), $estimate->file));
    }

    /** Somebody deletes the photo while the small copy is being made of what was read before. Nobody would ever delete that one. */
    public function test_a_photo_that_is_deleted_meanwhile_leaves_no_small_copy(): void
    {
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $photo = $report->attachments()->sole();
        DB::table('attachments')->delete();
        $this->assertNull($photo->tile());
        $this->assertSame([$photo->path], Storage::disk('local')->allFiles());
    }

    /**
     * A picture as a phone keeps it: next to it stands how to turn it and where it was taken.
     *
     * @param  string  $order  phones write their numbers from the one end ("II") or from the other ("MM")
     * @return array{string, string} the picture, and what stands in it about the place
     */
    private function fromPhone(string $order): array
    {
        [$short, $long] = $order === 'II' ? ['v', 'V'] : ['n', 'N'];
        $entry = fn (int $tag, int $type, int $count, string $value) => pack("{$short}2{$long}", $tag, $type, $count).str_pad($value, 4, "\0");
        // The list with the place begins at 38. Latitude and longitude do not fit into it and stand behind it, at 92 and 116.
        $exif = $order.pack("{$short}{$long}{$short}", 42, 8, 2).$entry(0x0112, 3, 1, pack($short, 6)).$entry(0x8825, 4, 1, pack($long, 38)).pack($long, 0)
            .($place = pack($short, 4).$entry(1, 2, 2, 'N').$entry(2, 5, 3, pack($long, 92)).$entry(3, 2, 2, 'E').$entry(4, 5, 3, pack($long, 116)).pack("{$long}*", 0, 40, 1, 24, 1, 3348, 100, 49, 1, 52, 1, 156, 100));
        ob_start();
        imagejpeg(imagecreatetruecolor(60, 40));

        return [substr_replace(ob_get_clean(), "\xFF\xE1".pack('n', strlen($exif) + 8)."Exif\0\0{$exif}", 2, 0), $place];
    }

    /** Papers are photographed with a phone too, and the manager may open one to the customer. */
    public function test_a_photographed_paper_does_not_say_where_it_was_taken(): void
    {
        foreach (['II', 'MM'] as $order) {
            [$photo, $place] = $this->fromPhone($order);
            $send = fn () => $this->switchTo('manager')->post(route('cabinet.upload', $this->project->id), ['file' => $this->upload("{$order}.jpg", $photo)])->assertRedirect();
            $send()->assertSessionHas('success');
            $file = Attachment::where('original_name', "{$order}.jpg")->sole();
            // Nothing else has changed: neither the picture nor how it is turned.
            $this->assertSame(str_replace($place, str_repeat("\0", strlen($place)), $photo), $kept = Storage::disk('local')->get($file->path));
            $this->assertSame([40, 60], array_slice(getimagesizefromstring(Photo::shrink(Storage::disk('local')->path($file->path))), 0, 2));
            // The same file sent once more is still known by its name and its length.
            $send();
            $this->assertSame([1, strlen($photo)], [Attachment::where('original_name', "{$order}.jpg")->count(), $file->size]);
        }
        // A picture that says nothing about a place stays as it is, and one that is cut off breaks nothing.
        $this->assertSame($plain = $this->picture()->getContent(), Photo::withoutPlace($plain));
        foreach ([...array_map(fn (int $length) => substr($photo, 0, $length), range(0, strpos($photo, $place) + strlen($place))), "\xFF\xD8\xFF\xE1\x00\x04Exif\0\0"] as $broken) {
            $this->assertSame(strlen($broken), strlen(Photo::withoutPlace($broken)));
        }
    }

    /** Albums hold only small photos, but a paper may be any picture, and whoever types its address asks for a small copy of it. */
    public function test_a_picture_that_does_not_fit_into_memory_gets_no_small_copy(): void
    {
        $picture = $this->picture()->getContent();
        // Only its head says how large it is: 8 001 × 8 000.
        $large = substr_replace($picture, pack('n2', 8000, 8001), strpos($picture, "\xFF\xC0") + 5, 4);
        $this->assertSame([[8001, 8000], null], [array_slice(getimagesizefromstring($large), 0, 2), Photo::tile($large)]);
        $this->assertNotNull(Photo::tile($picture));
    }

    /** An album asks for twenty photos at once. Written by each of them, the session would bring back what has been closed meanwhile, and lose what is to be said. */
    public function test_a_photo_only_reads_the_session(): void
    {
        $report = $this->report();
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $photo = $report->attachments()->sole();
        $page = route('reports.show', $report->id);
        $this->get($page)->assertOk();
        $this->withSession(['_flash' => ['new' => ['success'], 'old' => []], 'success' => 'Hesabat göndərildi.']);
        session()->forget($marks = ['reminded_on', 'warned_on']);
        foreach (['files.tile', 'files.show'] as $name) {
            $answer = $this->get(route($name, $photo->id))->assertOk();
            $this->assertSame([$page, null, null], [session('_previous.url'), ...array_map(session(...), $marks)], $name);
            $this->assertNotContains(config('session.cookie'), array_map(fn ($cookie) => $cookie->getName(), $answer->headers->getCookies()), $name);
        }
        $this->get($page)->assertOk()->assertSee('Hesabat göndərildi.')->assertCookie(config('session.cookie'));
        $this->assertSame(today()->format('Y-m-d'), session('warned_on'));
        // Whoever opens a link to a file is brought to it after signing in. The small copies on a page are no such link.
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get(route('files.tile', $photo->id))->assertRedirect(route('login'));
        $this->get($file = route('files.show', $photo->id))->assertRedirect(route('login'))->assertCookie(config('session.cookie'));
        $this->assertSame($file, session('url.intended'));
    }
}
