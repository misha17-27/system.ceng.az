<?php

namespace Tests\Feature;

use App\Models\LogEntry;
use App\Models\Project;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\BuildsProject;
use Tests\TestCase;

/** The card of a project. */
class ProjectsTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-23 10:00');
        $this->buildProject();
    }

    public function test_a_second_press_makes_one_project(): void
    {
        $this->switchTo('manager')->get(route('projects.create'))->assertSee('name="form_key"', false);
        $form = ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'preparing', 'form_key' => $this->key()];
        foreach (['success' => 'Layihə yaradıldı.', 'warning' => 'Bu layihə artıq yaradılıb, təkrar yazılmadı.'] as $kind => $answer) {
            $this->post(route('projects.store'), $form)->assertRedirect(route('projects.show', $this->project->id + 1))->assertSessionHas($kind, $answer);
        }
        $this->assertSame([2, 1], [Project::count(), LogEntry::where('text', 'Layihə yaradıldı')->count()]);
        // The same name in a new form is another project.
        $this->post(route('projects.store'), [...$form, 'form_key' => $this->key()])->assertSessionHas('success');
        $this->assertSame(['L-002', 'L-003'], Project::where('name', 'Bağça')->orderBy('id')->pluck('code')->all());
    }

    public function test_a_code_that_was_given_out_in_the_same_moment_is_not_an_error(): void
    {
        $this->meanwhile(fn () => Project::create(['name' => 'Eyni anda', 'customer_id' => $this->project->customer_id]), after: 'select "code" from "projects"');
        $this->switchTo('manager')->post(route('projects.store'), ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'preparing', 'form_key' => $this->key()])->assertSessionHas('success');
        $this->assertSame('L-002', Project::where('name', 'Bağça')->sole()->code);
    }

    public function test_a_year_of_two_digits_is_refused_in_the_card(): void
    {
        $form = ['name' => 'Bağça', 'customer_id' => $this->project->customer_id, 'status' => 'preparing', 'form_key' => $this->key()];
        foreach (['starts_on', 'ends_on'] as $day) {
            $this->switchTo('manager')->post(route('projects.store'), [...$form, $day => '0026-12-30'])->assertSessionHasErrors([$day => 'Tarixi yoxlayın: ili dörd rəqəmlə yazın.']);
            $this->put(route('projects.update', $this->project->id), [...$form, $day => '0026-12-30'])->assertSessionHasErrors($day);
        }
        $this->post(route('projects.store'), [...$form, 'starts_on' => '2027-02-01', 'ends_on' => '2027-01-01'])->assertSessionHasErrors(['ends_on' => 'Bitmə tarixi başlanğıcdan əvvəl ola bilməz.']);
        $this->assertSame([1, null, null], [Project::count(), $this->project->refresh()->starts_on, $this->project->ends_on]);
        $this->post(route('projects.store'), [...$form, 'starts_on' => '2026-12-01', 'ends_on' => '2027-06-30'])->assertSessionHas('success');
    }
}
