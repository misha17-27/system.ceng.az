<?php

namespace Tests\Feature;

use App\Models\Approval;
use App\Models\Change;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** Handing over and closing, with the check of step 22. */
class FinishTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    private function mark(): string
    {
        return $this->versionOf(route('projects.finish', $this->project->id));
    }

    public function test_a_building_is_handed_over_with_a_debt(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8']);
        $deal = $this->deal('Elşən', 'volume', '8', $line);
        $this->accepted($line, '180', [$deal->id => '180']);
        $this->payPerformer($deal, $bank = $this->account(), '1000');
        $page = route('projects.finish', $this->project->id);
        $this->assertStringContainsString('Ödənilməyib', $said = $this->said($this->switchTo('director')->get($page)->assertOk()));
        $this->assertStringContainsString('Ustalara və texnikaya borc 440,00 AZN', $said);
        // A manager without the right to prices reads that there is something, and not how much.
        $this->assertStringContainsString('Ustalara və texnikaya borc var', $said = $this->said($this->switchTo('manager')->get($page)->assertOk()));
        $this->assertStringNotContainsString('440,00', $said);

        $this->post($page, ['handed_on' => '2026-12-24'])->assertSessionHasErrors(['handed_on' => 'Bu gün hələ gəlməyib.']);
        $this->post($page, ['handed_on' => '2026-12-22', 'file' => $this->upload('akt.pdf', '%PDF-1.4 akt')])->assertSessionHas('success');
        // Pressed twice, or on a page that has been open since: the day stays, and the paper is not kept again.
        $this->post($page, ['handed_on' => '2026-12-21', 'file' => $this->upload('akt.pdf', '%PDF-1.4 akt')])->assertSessionHas('warning', 'Bu obyekt artıq təhvil verilib: 22.12.2026. Gün səhvdirsə, təhvili geri alın.');
        $this->assertSame(['handed', '2026-12-22'], [$this->project->refresh()->status, $this->project->handed_on->format('Y-m-d')]);
        $this->assertFalse($this->project->attachments()->sole()->visible_to_customer);
        $this->assertSame(['1440.00', '1000.00', '440.00', '0.00'], $this->owed($deal));

        $this->switchTo('director')->post(route('projects.close', $this->project->id), ['version' => $this->mark()])->assertSessionHas('success', 'Layihə bağlandı.');
        $this->assertSame(['closed', '2026-12-23'], [$this->project->refresh()->status, $this->project->closed_on->format('Y-m-d')]);
        $this->payPerformer($deal, $bank, '40');
        $this->assertSame('400.00', $this->owed($deal)[2]);
        $this->reopenProject()->assertSessionHas('success');
        $this->assertSame(['handed', '2026-12-22', null], [$this->project->refresh()->status, $this->project->handed_on->format('Y-m-d'), $this->project->closed_on]);
        $this->post(route('projects.unhand', $this->project->id), ['reason' => 'İş davam edir'])->assertSessionHas('success');
        $this->assertSame(['active', null], [$this->project->refresh()->status, $this->project->handed_on]);
    }

    public function test_whatever_has_changed_since_stops_the_closing(): void
    {
        $line = $this->line('1', '500', more: ['kind' => 'work', 'purchase_price' => null, 'labor_price' => '8']);
        $deal = $this->deal('Elşən', 'fixed', '800', $line);
        $seen = $this->switchTo('director')->mark();
        // Written by the manager, it waits for the director.
        $this->accrue($deal);
        $close = fn (string $mark) => $this->switchTo('director')->from(route('projects.finish', $this->project->id))->post(route('projects.close', $this->project->id), ['version' => $mark]);
        $close($seen)->assertSessionHasErrors(['project' => 'Siz baxarkən layihədə nəsə dəyişib, layihə hələ bağlanmayıb. Siyahıya yenidən baxın və bir də basın.']);
        $close('')->assertSessionHasErrors('project');
        $this->assertSame('active', $this->project->refresh()->status);
        $this->assertStringContainsString('Hesablama təsdiq gözləyir Elşən, Darvazanın quraşdırılması (B01-001) 1', $this->said($this->get(route('projects.finish', $this->project->id))));
        $close($this->mark())->assertSessionHasNoErrors();
        $this->assertSame('closed', $this->project->refresh()->status);
    }

    public function test_what_waits_for_the_customer_is_taken_back(): void
    {
        $this->represent('customer');
        $question = $this->sendToCustomer($this->askCustomer($this->line('1', '100')));
        DB::table('changes')->insert(['project_id' => $this->project->id, 'number' => 1, 'status' => 'asked', 'what' => 'Əlavə iş', 'asked_by' => 'phone', 'days' => 0, 'user_id' => $this->people['manager']->id, 'form_key' => $this->key()]);
        $this->switchTo('director');
        $said = $this->said($this->get(route('projects.finish', $this->project->id))->assertOk());
        $this->assertStringContainsString('Sifarişçinin cavab vermədiyi sorğular. Layihə bağlananda geri götürüləcək 1 Qərar verilməyən dəyişiklik sorğuları. Layihə bağlananda geri götürüləcək 1', $said);
        $this->post(route('projects.close', $this->project->id), ['version' => $this->mark()])->assertSessionHasNoErrors();
        $this->assertSame(['cancelled', 'Layihə bağlanıb'], [Approval::findOrFail($question->id)->status, Approval::findOrFail($question->id)->cancel_reason]);
        $this->assertSame(['withdrawn', 'Layihə bağlanıb'], [Change::sole()->status, Change::sole()->decide_reason]);
        $this->assertSame('closed', Project::findOrFail($this->project->id)->status);
    }
}
