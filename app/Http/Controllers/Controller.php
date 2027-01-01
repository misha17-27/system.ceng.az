<?php

namespace App\Http\Controllers;

use App\Models\Drawing;
use App\Models\Estimate;
use App\Models\Project;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

abstract class Controller
{
    /** How many documents a list shows at a time; the older ones are a button away. */
    protected const PAGE = 50;

    /** A date box in the browser turns a year typed as "26" into 0026. */
    protected const DAY = 'date_format:Y-m-d|after:2000-01-01';

    /** Someone else's project does not exist for this person. */
    protected function project(Request $request, int $id, bool $tenders = false): Project
    {
        return $request->user()->visibleProjects($tenders)->findOrFail($id);
    }

    /** A closed project can only be read. */
    protected function openProject(Request $request, int $id): Project
    {
        return $this->mustBeOpen($this->project($request, $id));
    }

    protected function mustBeOpen(Project $project): Project
    {
        if ($project->isClosed()) {
            // The page of the project is not for the customer.
            throw new HttpResponseException(redirect()->route(auth()->user()->isOutsider() ? 'cabinet.show' : 'projects.show', $project->id)->with('warning', Project::CLOSED));
        }

        return $project;
    }

    /** What the customer has answered already does not change until the tender is opened again. */
    protected function mustBeUndecided(Project $project): Project
    {
        if ($locked = $project->tender?->locked()) {
            throw new HttpResponseException(redirect()->route('tenders.show', $project->id)->with('warning', $locked));
        }

        return $project;
    }

    /** A closed project and a tender that has been decided take no more estimates and drawings, and no new versions of them. */
    protected function mustBeInWork(Project $project): Project
    {
        $this->mustBeOpen($project);

        return $project->isTender() ? $this->mustBeUndecided($project) : $project;
    }

    /** What was written down from a former version of a drawing stays as it was. */
    protected function mustBeLast(Drawing $drawing): Drawing
    {
        if (! $drawing->isPresent()) {
            throw new HttpResponseException(redirect()->route('drawings.show', $drawing->id)->with('warning', 'Bu sənədin daha yeni versiyası var. Dəyişikliyi orada edin.'));
        }

        return $drawing;
    }

    protected function estimate(Request $request, int $id): Estimate
    {
        return Estimate::with('project')->whereIn('project_id', $request->user()->visibleProjects(tenders: true)->select('projects.id'))->findOrFail($id);
    }

    /** A file that somebody has sent never changes. Only what was typed here does, and only until the customer has answered. */
    protected function handmade(Request $request, int $id): Estimate
    {
        $estimate = $this->estimate($request, $id);
        if (! $estimate->isHandmade()) {
            abort_unless($estimate->versions()->where('file', '')->exists(), 404);
            // A colleague has gone on with it in Excel while the form was open.
            throw new HttpResponseException(redirect()->route('estimates.show', $id)->with('warning', Estimate::FROM_FILE.$this->unsaved($request)));
        }
        $this->mustBeUndecided($estimate->project);

        return $estimate;
    }

    /** What was typed about a line of the estimate and has no form to go back to. */
    protected function unsaved(Request $request): string
    {
        $typed = $request->isMethod('get') ? $request->old() : $request->all();
        $said = collect([$typed['name'] ?? '', $typed['spec'] ?? '', trim(($typed['quantity'] ?? '').' '.($typed['unit'] ?? ''))])->filter()->implode(', ');

        return $said === '' ? '' : ' Yazdığınız mövqe saxlanılmadı: '.Str::limit($said, 400).'.';
    }

    /** A page of a list that was put together here and not by the database. If the list has become shorter since, it is the last page that is left. */
    protected function paged(Collection $items, string $name = 'sehife', int $size = self::PAGE): Paginator
    {
        $page = min(Paginator::resolveCurrentPage($name), max(1, (int) ceil($items->count() / $size)));

        return (new Paginator($items->slice(($page - 1) * $size, $size + 1)->values(), $size, $page, ['path' => Paginator::resolveCurrentPath(), 'pageName' => $name]))->withQueryString();
    }

    /** To one part of a long page. The browser goes straight there, so what has been done is said in that part and not at the top. */
    protected function toPart(string $url, string $part): RedirectResponse
    {
        return redirect()->to("{$url}#{$part}")->with('place', $part);
    }

    /** A short text from the address line; anything that is not text counts as empty. */
    protected function word(Request $request, string $key, int $most = 100): string
    {
        $value = $request->query($key);

        return is_string($value) ? trim(mb_substr($value, 0, $most)) : '';
    }

    /** From the address line. The month so far, unless other days were asked for. */
    protected function period(Request $request): array
    {
        return ['bas' => $this->word($request, 'bas') ?: today()->startOfMonth()->format('Y-m-d'), 'son' => $this->word($request, 'son') ?: today()->format('Y-m-d')];
    }

    protected function checkPeriod(array $period): Validator
    {
        return validator($period, ['bas' => self::DAY, 'son' => self::DAY.'|after_or_equal:bas', 'gun' => self::DAY], ['son.after_or_equal' => 'Dövrün sonu əvvəlindən tez ola bilməz.']);
    }

    /**
     * By which day somebody has to do a work. Nobody gets one whose day is over: they could not do it in time any more, and it would lower their score at once.
     * A day that has passed since stays only with the person who had the work before.
     *
     * @param  string  $day  the field of the day
     * @param  ?Model  $work  as it was, null for a new one
     * @param  string  $person  the field of the one who has to do it
     * @return array{string, string} the rule for the day, and what the page says when it is over
     */
    protected static function lastDay(Request $request, string $day, ?Model $work = null, string $person = ''): array
    {
        $isKept = $work && $request->input($day) === $work->$day->format('Y-m-d');

        return ['required|'.self::DAY.($isKept && (int) $request->input($person) === $work->$person ? '' : '|after_or_equal:today'), $isKept ? 'Son tarix keçib. Yeni əməkdaş üçün yeni tarix yazın.' : 'Son tarix bugündən əvvəl ola bilməz.'];
    }

    /** A mark of what the person saw when the form was opened. */
    public static function version(Model $record): string
    {
        return seen([$record->getAttributes(), collect($record->getRelations())->filter(fn ($relation) => is_iterable($relation))->map->toArray()]);
    }

    /** Two people may save the same card at the same moment: the second one waits here for the first. For what belongs to a project there is Project::exclusively(). */
    protected function hold(Model $card): void
    {
        $card->newQuery()->whereKey($card->getKey())->toBase()->update(['name' => DB::raw('name')]);
    }

    /**
     * Someone may have saved the same record while this form was open.
     *
     * @param  array  $data  what the form writes into it, if that is known here
     */
    protected function guardVersion(Request $request, Model $record, array $data = []): void
    {
        if ($record->exists && $request->input('version') !== self::version($record) && ! ($data && is_written($record, $data))) {
            throw ValidationException::withMessages(['project' => 'Siz yazarkən başqa əməkdaş bu məlumatı dəyişib. Sizin yazdıqlarınız aşağıda qalıb: yoxlayın və yenidən saxlayın.']);
        }
    }

    /** On a page with several forms: shows the refusal inside its own form and opens the page at that place. */
    protected function inBag(string $bag, callable $work): mixed
    {
        try {
            return $work();
        } catch (ValidationException $refusal) {
            // What concerns the whole page is shown at its top.
            throw isset($refusal->errors()['project']) ? $refusal : $refusal->errorBag($bag)->redirectTo(url()->previous()."#{$bag}");
        }
    }

    /** A question with a reason is answered about what the page showed, and somebody may have changed it since. The refusal stands at the reason, which stays as it was typed. */
    protected function guardAnswer(Request $request, Model $record): void
    {
        if ($request->input('version') !== self::version($record->withoutRelations())) {
            throw ValidationException::withMessages(['reason' => 'Siz yazarkən başqa əməkdaş bu işi dəyişib. Yuxarıda indiki vəziyyətə baxın, lazımdırsa, yenidən basın.']);
        }
    }

    protected function reason(Request $request, string $bag): string
    {
        return $this->inBag($bag, fn () => $request->validate(['reason' => 'required|string|max:300'], ['reason.required' => 'Səbəbi yazın.'])['reason']);
    }
}
