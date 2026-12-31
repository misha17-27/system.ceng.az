<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\FindsChanges;
use App\Http\Controllers\Concerns\TakesFiles;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use App\Support\Change\ChangeTurn;
use App\Support\Change\CustomerView;
use App\Support\Control\Cabinet;
use App\Support\Drawing\DrawingCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** From the manager to the director, to the customer and back, and the decision. The customer answers in CabinetChangeController. */
class ChangeAnswerController extends Controller
{
    use FindsChanges, TakesFiles;

    /** Within how many days an answer is asked for, unless the director writes another day. */
    private const DAYS = 7;

    /** Pages of one paper. */
    public const PAPERS = 5;

    public function __construct(private Changes $changes) {}

    public function forward(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $note = $request->validate(['note' => 'nullable|string|max:1000'])['note'] ?? null;

        if ($this->changes->forward($change, $request->user(), $note, $this->unchanged($request))) {
            return $this->back($change)->with('success', 'Sorğu şirkət rəhbərinə göndərildi.');
        }

        // The director has another opinion before their eyes: the one that was typed now stands on the page once more, see changes.actions.
        return $this->back($change)->with('warning', 'Bu sorğu artıq şirkət rəhbərindədir.')->withInput($note === $change->note ? [] : ['note' => $note]);
    }

    public function giveBack(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $done = $this->sayWhy($request, $change, 'giveBack', 'geri');

        return $this->back($change)->with(...$done ? ['success', 'Sorğu yenidən hesablanır.'] : ['warning', 'Bu sorğu artıq yenidən hesablanır.']);
    }

    /** What the customer has said on paper, in a letter or in a messenger. */
    public function paper(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $done = $this->inBag('kagiz', function () use ($request, $change) {
            [$rules, $texts] = $this->fileRules($request, self::PAPERS, 10);
            $data = $request->validate([
                ...$rules, 'form_key' => 'required|uuid', 'answer' => ['required', Rule::in(array_keys(ChangeAnswer::ANSWERS))], 'name' => 'required|string|max:150',
                'dated_on' => 'required|'.self::DAY.'|before_or_equal:today', 'comment' => 'nullable|string|max:1000|required_if:answer,no',
            ], [
                ...$texts, 'files.required' => Changes::PAPERLESS, 'answer.*' => 'Sifarişçi razıdır, ya yox? Seçin.', 'name.required' => 'Kim cavab verib? Adını yazın.',
                'dated_on.required' => 'Nə vaxt cavab verib? Tarixi yazın.', 'dated_on.before_or_equal' => 'Bu tarix hələ gəlməyib.', 'comment.required_if' => 'Sifarişçi niyə razı deyil? Yazın.',
            ]);

            return $this->changes->paper($change, $request->user(), ['comment' => null, ...Arr::except($data, 'files')], $data['files'], function (ChangeAnswer $sheet) use ($request) {
                if ($request->input('version') !== $sheet->mark()) {
                    throw ValidationException::withMessages(['project' => Changes::OUTDATED]);
                }
            });
        });

        return $this->back($change)->with(...match (true) {
            ! $done => ['warning', 'Bu cavab artıq yazılıb, təkrar yazılmadı.'],
            $change->status === 'approved' => ['success', 'İmzalı vərəq əlavə edildi.'],
            default => ['success', 'Sifarişçinin cavabı yazıldı.'],
        });
    }

    /** A wrong paper. The customer opens it as well. */
    public function detach(Request $request, int $id, int $line)
    {
        $change = $this->openChange($request, $id);
        $reason = $this->reason($request, $bag = "sil{$line}");
        $this->inBag($bag, fn () => $this->changes->dropPaper($change, $request->user(), $line, $reason));

        // The second press of the button finds nothing, and that is no mistake.
        return $this->toPart(route('changes.show', $id), 'cavablar')->with('success', 'Fayl silindi.');
    }

    /** The sheet as the customer will read it, and what has to be said before it goes. */
    public function create(Request $request, int $id)
    {
        $change = $this->openChange($request, $id)->load(['attachments.user', 'answers.user']);
        $check = new ChangeCheck($change);
        $sums = $check->sums;
        if (! (new ChangeTurn($check, $request->user()))->may('send')) {
            return $this->back($change)->with('warning', match (true) {
                ! in_array($change->status, ['counting', 'deciding'], true) => 'Sorğunun vəziyyəti: “'.Change::STATUSES[$change->status].'”. Onu indi göndərmək olmaz.',
                $sums->isEmpty() => 'Hələ heç nə hesablanmayıb: sifarişçiyə göndərməyə bir şey yoxdur.',
                default => $sums->needsConsent() ? Changes::AGREED : Changes::UNASKED,
            });
        }
        $sheet = Changes::preview($sums);

        return view('changes.send', [
            'change' => $change, 'project' => $change->project, 'check' => $check, 'sums' => $sums, 'turn' => new ChangeTurn($check, $request->user()), 'sheet' => $sheet, 'now' => CustomerView::contract($sheet), 'contract' => $change->project->contract,
            'rows' => array_slice($sheet->lines, 0, self::PAGE), 'people' => $change->project->representatives('may_agree'), 'answerBy' => today()->addDays(self::DAYS)->format('Y-m-d'),
        ]);
    }

    public function send(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $data = $request->validate(['form_key' => 'required|uuid', 'answer_by' => 'required|'.self::DAY.'|after_or_equal:today', 'ticked' => 'array', 'ticked.*' => 'integer'], [
            'answer_by.required' => 'Cavab hansı günə qədər lazımdır? Tarixi yazın.', 'answer_by.after_or_equal' => 'Bu gün artıq keçib. Bugünkü və ya sonrakı tarixi yazın.',
        ]);
        $sheet = $this->changes->send($change, $request->user(), $data['answer_by'], array_map(intval(...), array_values($data['ticked'] ?? [])), $data['form_key'], $this->unchanged($request));

        return $this->back($change)->with(...$sheet->wasRecentlyCreated ? ['success', "Vərəq sifarişçiyə göndərildi. Cavab {$sheet->answer_by->format('d.m.Y')} tarixinə qədər gözlənilir."] : ['warning', 'Bu vərəq artıq göndərilib, təkrar göndərilmədi.']);
    }

    /** The director has put a tick at the wrong file. The customer opens it no longer, and with the next sheet it can be ticked anew. */
    public function hide(Request $request, Cabinet $cabinet, int $id, int $line)
    {
        $change = $this->openChange($request, $id);
        if ($file = $change->attachments()->find($line)) {
            $cabinet->show($change->project, $file, false);
        }

        return $this->toPart(route('changes.show', $id), 'fayllar')->with('success', 'Fayl sifarişçidən gizlədildi.');
    }

    public function approve(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        if (! $this->changes->approve($change, $request->user(), $this->unchanged($request))) {
            return $this->back($change)->with('warning', 'Bu dəyişiklik artıq təsdiqlənib.');
        }
        $contract = $change->project->contract;
        // Somebody has planned another day for the project, and that is not for the contract to change.
        $day = $change->project->ends_on?->isSameDay($contract->endsOn()) === false && $change->days !== 0 ? " Layihənin öz son günü dəyişmədi: {$change->project->ends_on->format('d.m.Y')}." : '';

        return $this->back($change)->with('success', 'Dəyişiklik təsdiqləndi. Müqavilə indi '.azn($contract->sum())." AZN, son gün {$contract->endsOn()->format('d.m.Y')}.{$day}".DrawingCheck::again($change->project));
    }

    public function refuse(Request $request, int $id)
    {
        $change = $this->openChange($request, $id);
        $done = $this->sayWhy($request, $change, 'refuse', 'redd');

        return $this->back($change)->with(...$done ? ['success', 'Dəyişiklik rədd edildi.'] : ['warning', 'Bu dəyişiklik artıq rədd edilib.']);
    }
}
