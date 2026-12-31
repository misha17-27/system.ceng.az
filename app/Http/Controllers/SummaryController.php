<?php

namespace App\Http\Controllers;

use App\Models\EstimateLine;
use App\Support\Change\Changes;
use App\Support\Money\ProjectMoney;
use App\Support\Money\Sums;
use App\Support\Summary\Choice;
use App\Support\Summary\CostsReport;
use App\Support\Summary\CustomersReport;
use App\Support\Summary\Expected;
use App\Support\Summary\PlanReport;
use App\Support\Summary\Report;
use App\Support\Summary\StatementReport;
use App\Support\Summary\Table;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\Request;

class SummaryController extends Controller
{
    /** Address => name, right, class and the name of its route */
    public const REPORTS = [
        'plan-fakt' => ['Plan və fakt', 'see-sale', PlanReport::class, 'plan'],
        'xercler' => ['Bütün xərclər', 'see-costs', CostsReport::class, 'costs'],
        'hesablasma' => ['Hesablaşma çıxarışı', 'see-statements', StatementReport::class, 'statement'],
        'sifarisciler' => ['Sifarişçilərlə hesablaşma', 'see-settlements', CustomersReport::class, 'customers'],
    ];

    /** The reports that are open to this person. Whoever has only one is there at once. */
    public function index(Request $request)
    {
        $open = $this->open($request);
        if (count($open) === 1) {
            return redirect()->route('summary.'.current($open)[3]);
        }

        return view('summary.index', ['reports' => $open, 'about' => [
            'plan-fakt' => $request->user()->seesCosts() ? 'Hər mövqe üzrə görülən iş, onun planı və faktiki xərci' : 'Hər mövqe üzrə görülən iş və onun satışı',
            'xercler' => 'Layihələrin bütün xərcləri, növləri və sənədləri ilə', 'hesablasma' => 'Kimə nə qədər borcumuz var, sənədlər günlər üzrə',
            'sifarisciler' => 'Müqavilə məbləği, sifarişçidən gələn pul və qalan məbləğ',
        ]]);
    }

    /** @return array<string, array> those of REPORTS that this person may see */
    private function open(Request $request): array
    {
        return array_filter(self::REPORTS, fn (array $report) => $request->user()->can($report[1]));
    }

    public function show(Request $request, string $report)
    {
        [$made, $choice, $check] = $this->made($request, $report);
        // A day that is none is said at its field. Until it is right nothing is counted.
        $table = $check->fails() ? null : $made->table();

        return view('summary.show', ['key' => $report, 'open' => $this->open($request), 'title' => self::REPORTS[$report][0], 'choice' => $choice, 'report' => $made, 'table' => $table, 'rows' => $table?->page()])->withErrors($check);
    }

    public function excel(Request $request, string $report)
    {
        [$made, $choice, $check] = $this->made($request, $report);
        if ($check->fails()) {
            return redirect()->route('summary.'.self::REPORTS[$report][3], $choice->with());
        }

        return $made->table(isWhole: true, isExcel: true)->download(self::REPORTS[$report][0], $made->words(), str_replace('-', '_', $report), $choice->project);
    }

    public function print(Request $request, string $report)
    {
        [$made, $choice, $check] = $this->made($request, $report);
        if ($check->fails()) {
            return redirect()->route('summary.'.self::REPORTS[$report][3], $choice->with());
        }
        $table = $made->table(isWhole: true);

        return view('summary.print', ['key' => $report, 'title' => self::REPORTS[$report][0], 'choice' => $choice, 'report' => $made, 'table' => $table, 'isTooLong' => $table->count > Table::PAPER, 'back' => 'summary.'.self::REPORTS[$report][3]]);
    }

    /** "Gözlənilən nəticə": what it is made of, and the lines behind each part. */
    public function result(Request $request, int $id)
    {
        $project = $this->project($request, $id)->load(['sites', 'estimates']);
        $expected = new Expected([$id], $sums = new Sums([$id]));
        $found = $expected->of($project, $money = new ProjectMoney($project, $sums));
        $part = $this->word($request, 'hisse');
        $rows = $found !== null && in_array($part, [...Expected::PARTS, 'unknown'], true) ? $expected->linesOf($part)->simplePaginate(self::PAGE, pageName: 'sehife')->withQueryString() : null;

        return view('summary.result', ['project' => $project, 'found' => $found, 'money' => $money, 'waiting' => Changes::waiting([$id])[$id] ?? null, 'part' => $part, 'rows' => $rows, 'lines' => $rows ? EstimateLine::ofProject($project, array_column($rows->items(), 'id'), isLoaded: true) : []]);
    }

    /** @return array{Report, Choice, Validator} the last one says what is wrong with the days */
    private function made(Request $request, string $report): array
    {
        [, $right, $class] = self::REPORTS[$report];
        abort_unless($request->user()->can($right), 403);
        $check = $this->checkPeriod(array_filter(array_map(fn (string $key) => $this->word($request, $key), ['bas' => 'bas', 'son' => 'son', 'gun' => 'gun']), filled(...)));
        $choice = new Choice($request, $request->user(), $check->valid());

        return [new $class($choice), $choice, $check];
    }
}
