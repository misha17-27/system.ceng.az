<?php

namespace Tests\Feature;

use App\Models\DailyReport;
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

    private function open(string ...$sections): void
    {
        $this->switchTo('manager');
        app(Cabinet::class)->sections($this->project, $sections);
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
}
