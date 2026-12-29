<?php

namespace Tests\Feature;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\Project;
use App\Support\Control\Panel;
use App\Support\Estimate\Totals;
use App\Support\Notices;
use App\Support\Report\Progress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\BuildsProject;
use Tests\TestCase;

/** Thousands of lines are added up without making models of them. The figures must be the same as line by line. */
class LargeEstimateTest extends TestCase
{
    use BuildsProject, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildProject();
    }

    /** Lines of all kinds, with and without prices, in two estimates and three buildings. */
    private function fillEstimates(Project $project, int $seed): void
    {
        mt_srand($seed);
        $second = Estimate::create(['project_id' => $project->id, 'number' => 'S-2', 'vat' => 'ƏDV-siz', 'file' => 'y.xlsx', 'user_id' => $this->people['director']->id]);
        foreach (range(1, 60) as $n) {
            $price = fn (bool $known) => $known ? mt_rand(0, 99999999) / 10000 : null;
            $this->line((string) $n, (string) (mt_rand(1, 99999999) / 10000), 'B0'.mt_rand(1, 3), [
                'kind' => ['work', 'material', 'both'][mt_rand(0, 2)], 'sale_price' => $price(true), 'purchase_price' => $price(mt_rand(0, 3) > 0), 'labor_price' => $price(mt_rand(0, 3) > 0),
                ...($n % 2 ? ['estimate_id' => $second->id] : []),
            ], $project);
        }
    }

    private function figures(Totals $total): array
    {
        return [$total->count, $total->incomplete, ...array_map(fn ($sum) => azn($sum), [$total->sale, $total->cost, $total->profit])];
    }

    public function test_sums_of_whole_projects_are_the_same_as_line_by_line(): void
    {
        $other = $this->makeProject('Bağça');
        $this->fillEstimates($this->project, 1);
        $this->fillEstimates($other, 2);
        $parts = Totals::parts([$this->project->id, $other->id]);
        foreach ([$this->project, $other] as $project) {
            $lines = EstimateLine::whereIn('estimate_id', $project->estimates()->pluck('id'))->get();
            $mine = $parts->where('project_id', $project->id);
            $this->assertCount(60, $lines);
            $this->assertGreaterThan(0, (new Totals($lines))->incomplete);
            $this->assertSame($this->figures(new Totals($lines)), $this->figures(Totals::sum($mine)));
            $this->assertSame($this->figures(new Totals($lines)), $this->figures(Totals::of($project)));
            foreach (['estimate_id' => 2, 'site_id' => 3] as $by => $count) {
                $this->assertCount($count, $lines->groupBy($by));
                $lines->groupBy($by)->each(fn ($some, int $id) => $this->assertSame($this->figures(new Totals($some)), $this->figures(Totals::sum($mine->where($by, $id)))));
            }
        }
        $this->assertSame([0, 0, '0,00', '0,00', '0,00'], $this->figures(Totals::of($this->makeProject('Boş'))));
    }

    public function test_percent_is_counted_from_the_lines_that_have_been_worked_on(): void
    {
        $this->fillEstimates($this->project, 3);
        [$first, $second] = [$this->line('901', '10', more: ['sale_price' => '0.335']), $this->line('902', '100', more: ['sale_price' => '7.77'])];
        // 10 × 0,335 and no more, although 12 are done; 33,3333 × 7,77 = 258,999741
        $this->approve($this->reported([[$first, '12'], [$second, '33.3333']]))->assertSessionHasNoErrors();
        $progress = new Progress($this->project);
        $lines = EstimateLine::whereIn('estimate_id', $this->project->estimates()->pluck('id'))->get();
        $this->assertNumbers([(string) (new Totals($lines))->sale, '262.35'], [$progress->plan, $progress->done]);
        $this->assertNumbers([(string) $progress->done], [(new Panel($this->project))->progress()->done]);
    }

    public function test_the_list_of_projects_adds_up_only_for_those_who_see_the_sums(): void
    {
        $this->line('1', '100');
        $read = [];
        DB::listen(function ($query) use (&$read) {
            $read[] = $query->sql;
        });
        foreach (['foreman' => false, 'storekeeper' => false, 'buyer' => false, 'manager' => true, 'finance' => true, 'director' => true] as $who => $sees) {
            $read = [];
            $this->switchTo($who)->get(route('home'))->assertOk()->assertSee('<dt>Mövqe</dt><dd>1</dd>', false);
            $this->assertSame($sees, str_contains(implode(' ', $read), 'sale_price'), $who);
        }
        // More lines, projects and estimates do not make more queries.
        $count = function () use (&$read) {
            return count(array_filter($read, fn (string $sql) => str_contains($sql, 'estimate')));
        };
        $before = $count();
        foreach (['Bağça', 'Klinika'] as $n => $name) {
            $this->fillEstimates($this->makeProject($name), $n);
        }
        // The first page of a day looks once at every project that is new to it, and only then at the list.
        Notices::ofToday($this->people['director']);
        $read = [];
        $this->switchTo('director')->get(route('home'))->assertOk()->assertSee('Klinika');
        $this->assertSame($before, $count());
    }

    public function test_a_long_estimate_is_shown_in_pages_and_added_up_whole(): void
    {
        $estimate = $this->project->estimates()->first();
        $line = $this->line('1', '1', more: ['name' => 'Kərpic', 'sale_price' => '2', 'purchase_price' => '1', 'labor_price' => '0.5']);
        EstimateLine::insert(array_map(fn (int $n) => [...$line->getAttributes(), 'id' => $line->id + $n, 'position' => $n + 1, 'seq' => (string) ($n + 1), 'name' => $n < 250 ? 'Kərpic' : 'Sement'], range(1, 450)));
        $page = fn (array $query = []) => $this->switchTo('director')->get(route('estimates.show', [$estimate->id, ...$query]))->assertOk();

        $page()->assertSee('451 mövqe')->assertSee('(burada 1–200)')->assertSee('B01-001')->assertSee('B01-200')->assertDontSee('B01-201')->assertSee('Növbəti səhifə')->assertDontSee('Əvvəlki səhifə')
            ->assertSee('902,00 AZN')->assertSee('676,50 AZN')->assertSee('225,50 AZN');
        $page(['sehife' => 3])->assertSee('451 mövqe')->assertSee('(burada 401–451)')->assertSee('B01-451')->assertDontSee('B01-400')->assertDontSee('Növbəti səhifə')->assertSee('Əvvəlki səhifə')->assertSee('902,00 AZN');
        // The search goes through all of it and keeps its words from page to page.
        $page(['q' => 'sement'])->assertSee('201 mövqe')->assertSee('(burada 1–200)')->assertSee('402,00 AZN')->assertSee('q=sement&amp;sehife=2', false);
        $page(['q' => 'B01-451'])->assertSee('1 mövqe')->assertDontSee('burada')->assertDontSee('səhifə');
        // An old address, and the estimate has become shorter since: the last page that is left.
        $page(['sehife' => 9])->assertSee('(burada 401–451)')->assertSee('B01-451')->assertDontSee('Uyğun mövqe tapılmadı.');
    }
}
