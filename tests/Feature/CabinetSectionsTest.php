<?php

namespace Tests\Feature;

use App\Models\DailyReport;
use App\Models\LogEntry;
use App\Models\Project;
use App\Support\Control\Cabinet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** The parts of a project that are opened to the customer as a whole. */
class CabinetSectionsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** Nothing of this may reach the customer. */
    private const SECRETS = ['17,35', '6,47', 'Foreman', 'Usta xəstədir', 'Sabah davam', 'Metal MMC', 'Bank', 'geri qalır', 'Məsul', 'Elşən', 'Smetadan artıq', 'səbəbi gizlidir', '700,00'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    /** With the ticks of the page "Sifarişçi nəyi görsün?" as it is at this moment. */
    private function open(string ...$sections): void
    {
        $page = route('cabinet.files', $this->project->id);
        $mark = $this->switchTo('manager')->versionOf($page);
        $this->post(route('cabinet.sections', $this->project->id), ['sections' => $sections, 'version' => $mark])->assertRedirect($page)->assertSessionHas('success');
    }

    /** An approved report, seen by the customer or not. */
    private function reportOf(string $day, array $told = []): DailyReport
    {
        $line = $this->project->estimates()->first()?->lines()->first() ?? $this->line('1', '100');
        $report = $this->report(more: ['work_date' => $day]);
        $this->fill($report, [[$line, '10']]);
        $this->post(route('reports.send', $report->id))->assertSessionHasNoErrors();
        $this->switchTo('manager')->post(route('reports.approve', $report->id), ['version' => $this->versionOf(route('reports.show', $report->id)), ...$told])->assertSessionHas('success');

        return $report->refresh();
    }

    public function test_a_part_is_closed_until_somebody_opens_it(): void
    {
        foreach (array_keys(Cabinet::SECTIONS) as $section) {
            $url = route(Cabinet::PAGES[$section], $this->project->id);
            $this->switchTo('customer')->get($url)->assertNotFound();
            $this->get(route('cabinet.show', $this->project->id))->assertDontSee($url);
            $this->switchTo('manager')->get($url)->assertOk()->assertSee('Sifarişçi bu bölməni görmür');
            $this->switchTo('foreman')->get($url)->assertForbidden();
            $this->open($section);
            $this->switchTo('customer')->get(route('cabinet.show', $this->project->id))->assertSee($url);
            $this->get($url)->assertOk()->assertDontSee('Sifarişçi bu');
            $this->switchTo('manager')->get($url)->assertOk()->assertSee('Sifarişçi bu səhifəni belə görür.');
            $this->open();
            $this->switchTo('customer')->get($url)->assertNotFound();
        }
    }

    public function test_what_the_customer_reads(): void
    {
        [$line, $other] = [$this->line('1', '100', more: ['purchase_price' => '17.35', 'labor_price' => '6.47']), $this->line('2', '50', more: ['name' => 'Suvaq'])];
        $this->inForce($line, '100', '2026-12-14', '2027-01-09');
        // What nobody has approved yet is no plan.
        $this->planned($other, '50', '2027-01-11', '2027-01-16');
        $report = $this->report(more: ['work_date' => '2026-12-22', 'plan_tomorrow' => 'Sabah davam', 'lost_hours' => '2', 'idle_reason' => 'Usta xəstədir']);
        $this->fill($report, [[$line, '120']]);
        $this->post(route('reports.photos', $report->id), ['photos' => [$this->picture()]])->assertSessionHasNoErrors();
        $this->post(route('reports.send', $report->id));
        $this->approve($report)->assertSessionHasNoErrors();
        $photo = $report->attachments()->sole();
        $this->open('qrafik', 'hesabatlar', 'odenisler');
        $page = fn (string $section) => $this->said($this->switchTo('customer')->get(route(Cabinet::PAGES[$section], $this->project->id))->assertOk());

        $this->assertStringContainsString('Hələ açılmış hesabat yoxdur', $page('hesabatlar'));
        DB::table('daily_reports')->where('id', $report->id)->update(['visible_to_customer' => true, 'customer_note' => 'Dam bitdi']);
        $photo->forceFill(['visible_to_customer' => true])->save();
        // 120 are done, and the estimate has 100 of it.
        $this->assertStringContainsString('22.12.2026, Bina B01 Hava: Günəşli Dam bitdi Dam örtüyü 100 m²', $page('hesabatlar'));
        $this->assertStringContainsString('Dam örtüyü 14.12.2026 09.01.2027 100%', $page('qrafik'));
        $this->assertStringNotContainsString('Suvaq', $page('qrafik'));
        $this->income($bank = $this->account(), '500', ['document' => 'M-7']);
        $this->reverse($this->income($bank, '700'), 'səbəbi gizlidir')->assertSessionHasNoErrors();
        $this->assertStringContainsString('23.12.2026, sənəd № M-7 500,00 AZN', $page('odenisler'));
        foreach (array_keys(Cabinet::SECTIONS) as $section) {
            foreach (self::SECRETS as $secret) {
                $this->assertStringNotContainsString($secret, str_replace("\u{A0}", ' ', $this->switchTo('customer')->get(route(Cabinet::PAGES[$section], $this->project->id))->getContent()), "{$section}: {$secret}");
            }
        }

        // A correction takes the tick and the comment along. The old report is gone, and its photo, too, whatever address somebody has.
        $this->get(route('files.show', $photo->id))->assertOk();
        $this->switchTo('manager')->post(route('reports.correct', $report->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $report->id)->sole();
        $this->fill($new, [[$line, '60']]);
        $this->assertStringContainsString('100 m²', $page('hesabatlar'));
        $this->switchTo('manager')->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new->refresh(), 'director')->assertSessionHas('warning', 'Köhnə hesabatın 1 fotosu sifarişçi üçün bağlandı. Lazımdırsa, onları yeni hesabata əlavə edin.');
        $this->assertStringContainsString('Dam bitdi Dam örtüyü 60 m²', $page('hesabatlar'));
        $this->get(route('files.show', $photo->id))->assertNotFound();
        $this->get(route('files.tile', $photo->id))->assertNotFound();
    }

    public function test_a_long_schedule_stands_on_two_pages(): void
    {
        foreach (range(1, 51) as $number) {
            $this->planned($this->line((string) $number, '10', more: ['name' => "İş {$number}"]), '10', '2026-12-14', '2027-01-09');
        }
        $this->approveSchedule();
        $this->open('qrafik');
        $url = route(Cabinet::PAGES['qrafik'], $this->project->id);
        $works = function (int $page) use ($url): array {
            preg_match_all('/İş \d+ 14\.12\.2026/u', $this->said($this->switchTo('customer')->get("{$url}?sehife={$page}")->assertOk()), $found);

            return $found[0];
        };
        [$first, $second] = [$works(1), $works(2)];
        $this->assertSame([50, 1, 51], [count($first), count($second), count(array_unique([...$first, ...$second]))]);
    }

    public function test_the_manager_decides_and_the_director_only_where_there_is_none(): void
    {
        [$page, $save] = [route('cabinet.files', $this->project->id), route('cabinet.sections', $this->project->id)];
        $old = $this->switchTo('manager')->versionOf($page);
        $this->open('qrafik', 'odenisler');
        $this->assertSame('Sifarişçinin kabineti: açıldı: İş qrafiki, Ödənişlər və qalan məbləğ', LogEntry::latest('id')->value('text'));
        // Somebody has pressed the button on a page that was open since the morning: his ticks stay, and nothing is saved.
        $this->from($page)->followingRedirects()->post($save, ['sections' => ['hesabatlar'], 'version' => $old])->assertSee('başqa əməkdaş bu məlumatı dəyişib')->assertSeeInOrder(['value="hesabatlar" checked', 'value="odenisler" >'], false);
        $this->assertSame(['qrafik', 'odenisler'], $this->project->refresh()->cabinet);
        // The same once more is no mistake.
        $this->post($save, ['sections' => ['odenisler', 'qrafik'], 'version' => $old])->assertSessionHas('success', 'Heç nə dəyişmədi.');
        $this->post($save, ['sections' => ['maya'], 'version' => $old])->assertSessionHasErrors('sections.0');

        $report = $this->reportOf('2026-12-22');
        $this->switchTo('director')->get($page)->assertOk()->assertSee('Sifarişçi belə görəcək')->assertDontSee('type="checkbox"', false);
        foreach ([$save, route('cabinet.shown', $this->project->id), route('cabinet.note', [$this->project->id, $report->id])] as $url) {
            $this->post($url, ['sections' => []])->assertForbidden();
        }
        $this->people['manager']->forceFill(['is_active' => false])->save();
        $mark = $this->versionOf($page);
        $this->post($save, ['version' => $mark])->assertSessionHas('success', 'Yadda saxlanıldı. Sifarişçi indi bunları görür: bölmələrin heç birini.');
        $this->assertNull($this->project->refresh()->cabinet);
        $this->project->update(['status' => 'closed']);
        $this->get($page)->assertOk()->assertDontSee('type="checkbox"', false);
        $this->post($save, ['sections' => ['qrafik'], 'version' => $mark])->assertSessionHas('warning', Project::CLOSED);
    }

    public function test_a_report_is_opened_with_its_approval_on_its_page_or_in_the_list(): void
    {
        $asks = 'name="customer_note"';
        // As long as the reports are closed to the customer nobody is asked, and whatever is sent all the same counts for nothing.
        $first = $this->reportOf('2026-12-19', ['visible' => '1', 'customer_note' => 'Gizli']);
        $this->assertSame([false, null], [$first->visible_to_customer, $first->customer_note]);
        $this->get(route('reports.show', $first->id))->assertOk()->assertDontSee($asks, false);

        $this->open('hesabatlar');
        $second = $this->reportOf('2026-12-21', ['visible' => '1', 'customer_note' => 'Dam bitdi']);
        $this->assertSame([true, 'Dam bitdi', "{$second->title()} təsdiqləndi, sifarişçi görür"], [$second->visible_to_customer, $second->customer_note, LogEntry::where('text', 'like', '% təsdiqləndi%')->latest('id')->value('text')]);
        $reads = fn (): string => $this->said($this->switchTo('customer')->get(route('cabinet.reports', $this->project->id))->assertOk());
        $this->assertStringContainsString('21.12.2026, Bina B01 Hava: Günəşli Dam bitdi', $reads());
        $this->assertStringNotContainsString('19.12.2026', $reads());

        // Later on its page.
        $page = route('reports.show', $first->id);
        $form = ['visible' => '1', 'customer_note' => 'Divar', 'version' => $this->switchTo('manager')->versionOf($page)];
        $this->get($page)->assertSeeInOrder(['Sifarişçi üçün', 'Sifarişçi görsün', $asks], false);
        $this->post(route('cabinet.note', [$this->project->id, $first->id]), $form)->assertRedirect("{$page}#sifarisci")->assertSessionHas('success', 'Yadda saxlanıldı. Sifarişçi bu hesabatı görür.');
        $this->assertStringContainsString('19.12.2026, Bina B01 Hava: Günəşli Divar', $reads());
        // The second press finds it written, another text on the old page is refused.
        $this->switchTo('manager')->post(route('cabinet.note', [$this->project->id, $first->id]), $form)->assertSessionHas('success');
        $this->from($page)->followingRedirects()->post(route('cabinet.note', [$this->project->id, $first->id]), [...$form, 'customer_note' => 'Tavan'])->assertSee('başqa əməkdaş bunu dəyişib')->assertSee('Tavan');
        $this->assertSame('Divar', $first->refresh()->customer_note);
        $this->post(route('cabinet.note', [$this->project->id, $first->id]), [...$form, 'customer_note' => str_repeat('a', DailyReport::NOTE + 1)])->assertSessionHasErrors('customer_note');

        // In the list: only what this person has changed counts, and a colleague has closed the second one meanwhile.
        DB::table('daily_reports')->where('id', $second->id)->update(['visible_to_customer' => false]);
        $third = $this->reportOf('2026-12-22', ['customer_note' => '']);
        $this->switchTo('manager')->get(route('cabinet.files', $this->project->id))->assertSeeInOrder(['22.12.2026, Bina B01', '21.12.2026, Bina B01', '19.12.2026, Bina B01']);
        $this->post(route('cabinet.shown', $this->project->id), ['shown' => [$first->id => '1', $second->id => '1', $third->id => '0'], 'ticked' => [$second->id, $third->id]])
            ->assertSessionHas('warning', 'Sifarişçi üçün 1 hesabat açıldı, 1 hesabat bağlandı. Bu arada başqa əməkdaş 1 hesabatı açıb və ya bağlayıb, onun seçimi saxlanıldı. Siyahını yoxlayın.');
        $this->assertSame([false, false, true], array_map(fn (DailyReport $report) => $report->refresh()->visible_to_customer, [$first, $second, $third]));
        $this->assertSame('Sifarişçi üçün hesabatlar: açıldı 1, bağlandı 1', LogEntry::latest('id')->value('text'));

        // Corrected in the meantime: the customer reads the new one, and nothing is written into the old one any more.
        $mark = $this->versionOf(route('reports.show', $third->id));
        $this->post(route('reports.correct', $third->id), ['reason' => 'Səhv ölçülüb'])->assertSessionHasNoErrors();
        $new = DailyReport::where('corrects_id', $third->id)->sole();
        $this->post(route('reports.send', $new->id))->assertSessionHasNoErrors();
        $this->approve($new, 'director')->assertSessionHasNoErrors();
        $this->assertTrue($new->refresh()->visible_to_customer);
        $this->switchTo('manager')->post(route('cabinet.note', [$this->project->id, $third->id]), ['customer_note' => 'Köhnə', 'version' => $mark])->assertSessionHasErrors(['project' => 'Bu hesabat düzəldilib. Sifarişçi üçün yeni hesabatı açın.']);
        $this->post(route('cabinet.note', [$this->project->id, 99999]), $form)->assertNotFound();
        $this->get(route('cabinet.files', $this->project->id))->assertDontSee(route('reports.show', $third->id).'"', false)->assertSee(route('reports.show', $new->id));
    }
}
