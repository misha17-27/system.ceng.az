<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Models\Change;
use App\Models\ChangeLine;
use App\Models\ScheduleTask;
use App\Rules\Amount;
use App\Support\Change\ChangeCheck;
use App\Support\Change\ChangeDays;
use App\Support\Change\Changes;
use App\Support\Schedule\Workdays;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** By how many days a request moves the end of the contract, and what it does to the works of the schedule. */
class ChangeDaysController extends Controller
{
    use FindsChanges;

    /** The most that is taken for the working days of a contract: more than three years at once is a slip of the finger. */
    private const MOST_DAYS = 1000;

    public function __construct(private Changes $changes) {}

    public function edit(Request $request, int $id)
    {
        $change = $this->undecidedChange($request, $id);
        $check = new ChangeCheck($change);
        $days = $check->days();
        [$editable, $own, $foreseen] = [$days->editable(), $days->own(), $days->foreseen()];
        $works = $this->paged($editable);

        return view('changes.days', [
            'change' => $change, 'project' => $change->project, 'contract' => $change->project->contract, 'days' => $days, 'works' => $works, 'lines' => self::lines($check, $editable, $works->getCollection()),
            // Only on the first page: with every page of the works it would be asked again.
            'isTyped' => $change->isCounting() && $works->onFirstPage(), 'proposal' => $days->contractDays(), 'offered' => self::offered($change, $days),
            // A line that comes back may have its work there still.
            'newLines' => $check->sums->rows->filter(fn (ChangeLine $row) => $row->isNew() && ! $days->schedule->tasks->contains('estimate_line_id', $row->estimate_line_id))->count(),
            'leaving' => $own->diffKeys($editable), 'dropped' => $days->dropped(), 'followers' => $days->schedule->tasks->only(array_keys(array_diff_key($foreseen, $own->all())))->sortBy(fn (ScheduleTask $task) => $foreseen[$task->id][1])->values(),
            'version' => self::mark($check, $works->getCollection()),
        ]);
    }

    /**
     * What the form has in its boxes for the contract: what is written, and before anybody has written anything here the days that the schedule needs.
     *
     * @return array{string, ?int}
     */
    private static function offered(Change $change, ChangeDays $days): array
    {
        return match (true) {
            $change->days !== 0 => [$change->days > 0 ? 'longer' : 'shorter', abs($change->days)],
            $change->tasks->isEmpty() && ($more = $days->contractDays()) > 0 => ['longer', $more],
            default => ['same', null],
        };
    }

    /**
     * How much the lines of these works will have, and how much of it their works will have together.
     *
     * @param  Collection<int, ScheduleTask>  $editable
     * @param  Collection<int, ScheduleTask>  $works  those of one page
     * @return Collection<int, object{volume: BigDecimal, planned: BigDecimal, count: int}> by line
     */
    private static function lines(ChangeCheck $check, Collection $editable, Collection $works): Collection
    {
        [$volumes, $days] = [$check->sums->volumes(), $check->days()];

        return $editable->whereIn('estimate_line_id', $works->pluck('estimate_line_id')->unique()->all())->groupBy('estimate_line_id')->map(fn (Collection $tasks, int $line) => (object) [
            'volume' => $tasks->first()->line->plan()->plus($volumes[$line] ?? 0), 'planned' => $tasks->reduce(fn (BigDecimal $sum, ScheduleTask $task) => $sum->plus($days->shown($task)[0]), BigDecimal::zero()), 'count' => $tasks->count(),
        ]);
    }

    /**
     * What the form has shown and would write over.
     *
     * @param  Collection<int, ScheduleTask>  $works
     */
    private static function mark(ChangeCheck $check, Collection $works): string
    {
        [$days, $lines] = [$check->days(), self::lines($check, $check->days()->editable(), $works)];

        return seen([$check->change->only(['days', 'days_reason']), $works->map(function (ScheduleTask $task) use ($days, $lines) {
            [$volume, $starts, $ends] = $days->shown($task);

            return [$task->id, qty($task->quantity), $task->day('starts_on'), $task->day('ends_on'), qty($volume), $starts, $ends, qty($lines[$task->estimate_line_id]->volume)];
        })->all()]);
    }

    public function update(Request $request, int $id)
    {
        $change = $this->undecidedChange($request, $id);
        $check = new ChangeCheck($change);
        $works = $this->paged($editable = $check->days()->editable())->getCollection()->keyBy('id');
        $isTyped = $change->isCounting() && $request->integer('sehife') <= 1;
        $this->mustNotLoseDays($request, $change, $works->isNotEmpty());
        $data = $this->validated($request, $isTyped, $works, self::offered($change, $check->days())[1]);
        $typed = $works->map(fn (ScheduleTask $task, int $id) => [Amount::parse($data['works'][$id]['quantity']), $data['works'][$id]['starts_on'] ?? $task->day('starts_on'), $data['works'][$id]['ends_on'] ?? $task->day('ends_on')])->all();
        $this->mustFit($check, $editable, $works, $typed);
        $number = ! $isTyped ? null : match ($data['way']) {
            'longer' => (int) $data['days'],
            'shorter' => -(int) $data['days'],
            'same' => 0,
        };
        if ($number !== null && $change->project->contract->endsOn(more: $number)->isBefore($change->project->contract->starts_on)) {
            throw ValidationException::withMessages(['days' => 'Müqavilənin son günü ilk günündən ('.$change->project->contract->starts_on->format('d.m.Y').') əvvəl ola bilməz.']);
        }
        $before = $change->days;
        $isWritten = $this->changes->setDays($change, $request->user(), $number, isset($data['days_reason']) ? Text::clean($data['days_reason']) : null, $check->days()->kept($typed), function () use ($request, $change): void {
            $now = new ChangeCheck($change->load('tasks'));
            if ($request->input('version') !== self::mark($now, $this->paged($now->days()->editable())->getCollection())) {
                throw ValidationException::withMessages(['project' => 'Siz yazarkən bu sorğu və ya iş qrafiki dəyişib. Yeni rəqəmlərə baxın və yenidən saxlayın.']);
            }
        });

        return $this->onward($request, $change->load('tasks'), $isWritten, $change->days !== $before);
    }

    /** The days were typed while the request was counted, and it has gone on since: the form has no boxes for them any more. Nobody should find that out by chance. */
    private function mustNotLoseDays(Request $request, Change $change, bool $hasWorks): void
    {
        $sign = ['longer' => '+', 'shorter' => '-', 'same' => ''][(string) $request->input('way')] ?? null;
        $number = $sign === '' ? '0' : trim((string) $request->input('days'));
        if ($sign === null || $change->isCounting() || "{$sign}{$number}" === ($change->days > 0 ? '+' : '').$change->days) {
            return;
        }
        throw ValidationException::withMessages(['project' => 'Siz yazarkən bu sorğunun hesabı bitib, ona görə heç nə saxlanılmadı. Müddəti '.($sign === '' ? '' : "({$sign}".Str::limit($number, 10).' iş günü) ').'dəyişmək üçün sorğunu yenidən hesablamağa qaytarın.'.($hasWorks ? ' İşləri aşağıda yoxlayıb saxlaya bilərsiniz.' : '')]);
    }

    /**
     * @param  Collection<int, ScheduleTask>  $works  those that stand in the form
     * @param  ?int  $offered  the number that the form itself has put into the box
     */
    private function validated(Request $request, bool $isTyped, Collection $works, ?int $offered): array
    {
        $this->dropLeftOver($request, 'days', $offered);
        $isMoved = in_array($request->input('way'), ['longer', 'shorter'], true);
        $workday = fn (string $attribute, mixed $value, Closure $fail) => is_string($value) && preg_match('/^\d{4}-\d\d-\d\d$/', $value) && strtotime($value) && ! Workdays::isWorkday($value) ? $fail('Bazar günü iş günü deyil. Başqa gün seçin.') : null;
        $rules = $isTyped ? [
            'way' => ['required', Rule::in(['longer', 'shorter', 'same'])],
            'days' => $isMoved ? 'required|integer|min:1|max:'.self::MOST_DAYS : 'nullable|prohibited', 'days_reason' => $isMoved ? 'required|string|max:300' : 'nullable|string|max:300',
        ] : [];
        foreach ($works as $id => $task) {
            $rules["works.{$id}.quantity"] = ['required', new Amount(allowZero: true)];
            // Of a work that leaves the schedule the days do not matter any more.
            if (! Amount::parse($request->input("works.{$id}.quantity"))?->isZero()) {
                $rules["works.{$id}.starts_on"] = ['required', ...explode('|', self::DAY), 'before:2100-01-01', $workday];
                $rules["works.{$id}.ends_on"] = ['required', ...explode('|', self::DAY), 'before:2100-01-01', "after_or_equal:works.{$id}.starts_on", $workday];
            }
        }

        return $request->validate($rules, [
            'way.required' => 'Müddət uzanır, qısalır, yoxsa dəyişmir? Seçin.', 'days.required' => 'Neçə iş günü? Yazın.', 'days.prohibited' => 'Müddət dəyişmirsə, bu xananı boşaldın. Dəyişirsə, “Uzanır” və ya “Qısalır” seçin.',
            'days.integer' => 'Gün sayını tam rəqəmlə yazın.', 'days.min' => 'Gün sayını 1-dən başlayaraq yazın.', 'days.max' => 'Ən çox '.self::MOST_DAYS.' iş günü yazmaq olar.', 'days_reason.required' => 'Müddət niyə dəyişir? Səbəbini yazın.',
            'works.*.quantity.required' => 'Həcmi yazın. İş lazım deyilsə, 0 yazın.', 'works.*.starts_on.required' => 'İş nə vaxt başlayır? Yazın.', 'works.*.ends_on.required' => 'İş nə vaxt bitir? Yazın.',
            'works.*.ends_on.after_or_equal' => 'İş başlamazdan əvvəl bitə bilməz.', 'works.*.*.before' => 'İli düzgün yazın.',
        ]);
    }

    /**
     * The works of a line cannot have more together than the line will have.
     *
     * @param  Collection<int, ScheduleTask>  $editable
     * @param  Collection<int, ScheduleTask>  $works  those that stand in the form
     * @param  array<int, array{BigDecimal, string, string}>  $typed
     */
    private function mustFit(ChangeCheck $check, Collection $editable, Collection $works, array $typed): void
    {
        $wrong = [];
        foreach (self::lines($check, $editable, $works) as $line => $of) {
            $tasks = $works->where('estimate_line_id', $line);
            $planned = $tasks->reduce(fn (BigDecimal $sum, ScheduleTask $task) => $sum->plus($typed[$task->id][0])->minus($check->days()->shown($task)[0]), $of->planned);
            // A line of which nothing would be left is put right in its own form.
            if ($of->volume->isPositive() && $planned->isGreaterThan($of->volume)) {
                $unit = $tasks->first()->line->unit;
                $wrong["works.{$tasks->first()->id}.quantity"] = $of->count === 1 ? 'Mövqenin yeni həcmi: '.qty($of->volume)." {$unit}. İşə bundan çox yazmaq olmaz."
                    : 'İşlərin cəmi: '.qty($planned)." {$unit}, mövqenin yeni həcmi: ".qty($of->volume)." {$unit}. ".qty($planned->minus($of->volume))." {$unit} azaldın.";
            }
        }
        if ($wrong) {
            throw ValidationException::withMessages($wrong);
        }
    }

    /** To the next page of the works, or to that part of the request in which something has changed. */
    private function onward(Request $request, Change $change, bool $isWritten, bool $isMoved): RedirectResponse
    {
        $turn = match ($request->input('action')) {
            'next' => 1,
            'back' => -1,
            default => 0,
        };
        if ($turn !== 0) {
            $page = max(1, max(1, $request->integer('sehife')) + $turn);

            return redirect()->route('changes.days', [$change->id, ...$page > 1 ? ['sehife' => $page] : []]);
        }
        $check = new ChangeCheck($change);
        $part = match (true) {
            ! $isMoved && $check->days()->foreseen() !== [] => 'isler',
            ! $check->sums->isEmpty() => 'mebleg',
            default => null,
        };

        return ($part ? $this->toPart(route('changes.show', $change->id), $part) : $this->back($change))->with(...$isWritten ? ['success', 'Müddət və işlər yazıldı. Müqavilə və qrafik yalnız təsdiqdən sonra dəyişəcək.'] : ['warning', 'Burada yazılanlar artıq belədir, heç nə dəyişmədi.']);
    }
}
