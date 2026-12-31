<?php

namespace Tests\Feature;

use App\Models\Notice;
use App\Support\Notices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** The director is told once when a project has cost more than was planned. */
class OverspentTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    /** @return list<string> who has unread news of it */
    private function told(): array
    {
        auth()->login($this->people['director']);
        Notices::overspent();

        return Notice::where('type', 'cost')->whereNull('read_at')->get()->map(fn (Notice $notice) => "{$notice->notifiable_id} {$notice->data['text']}")->all();
    }

    public function test_once_for_every_plan(): void
    {
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
        // 100 at 12 + 5, and 10 without a price that are sold for 22: 1 920 in all.
        $line = $this->line('1', '100');
        $this->line('2', '10', more: ['name' => 'Suvaq', 'labor_price' => null]);
        $this->receive($this->ordered($line, '100', '12'), '100');
        $this->move($line, 'ver', '100')->assertSessionHasNoErrors();
        $this->useOnSite($line, '100');
        $this->spend('720');
        $this->assertSame([], $this->told(), 'just as much as was planned');
        $this->spend('0.01');
        $text = ["{$this->people['director']->id} L-001 Məktəb"];
        $this->assertSame($text, $this->told());
        $this->switchTo('director')->get(route('notices.open', Notice::where('type', 'cost')->sole()->id))->assertRedirect(route('summary.plan', ['layihe' => $this->project->id]));
        Notices::seen($this->people['director'], "cost:{$this->project->id}");
        $this->spend('100');
        $this->assertSame([], $this->told(), 'he knows it already');
        $line->forceFill(['quantity' => '101'])->save();
        $this->assertSame($text, $this->told(), 'another plan');
        $this->people['manager']->forceFill(['can_view_costs' => true])->save();
        $this->assertSame(1, Notice::where('type', 'cost')->count());
        // No estimate, no plan.
        $this->project = $this->makeProject('Bağça');
        $this->project->members()->attach(array_column($this->people, 'id'));
        $this->spend('100');
        Notices::overspent();
        $this->assertSame(1, Notice::where('type', 'cost')->count());
    }
}
