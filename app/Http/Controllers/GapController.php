<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\PicksWorks;
use App\Models\Difference;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Control\Tasks;
use App\Support\Drawing\DrawingCheck;
use App\Support\Drawing\Drawings;
use App\Support\Drawing\Gap;
use App\Support\Notices;
use App\Support\Supply\Supply;
use Brick\Math\BigDecimal;
use Closure;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** One difference between the drawings and the estimate, and what is decided about it. */
class GapController extends Controller
{
    use PicksWorks;

    public function __construct(private Drawings $drawings) {}

    /** The numbers may have been corrected since somebody was told of it: then there is no question any more. */
    private function gap(Project $project, string $ref, ?DrawingCheck $check = null): Gap
    {
        return ($check ?? DrawingCheck::questions($project))->find($ref) ?? (new DrawingCheck($project))->find($ref)
            ?? throw new HttpResponseException(redirect()->route('check', $project->id)->with('warning', 'Bu fərq artıq yoxdur: həcm düzəldilib və ya silinib.'));
    }

    public function show(Request $request, int $id, string $ref)
    {
        $user = $request->user();
        $project = $this->project($request, $id, tenders: true);
        Notices::seen($user, "difference:{$id}/{$ref}");
        $gap = $this->gap($project, $ref, $check = DrawingCheck::questions($project));
        if ($last = $gap->last()) {
            Notices::seen($user, $last->subject());
        }
        if ($gap->ref !== $ref) {
            $request->session()->reflash();

            return redirect()->route('gaps.show', [$id, $gap->ref]);
        }

        return view('check.gap', [
            'project' => $project, 'gap' => $gap, 'edits' => $edits = $project->isInWork(), 'people' => Tasks::people($project, 'checksDrawings'),
            'namesakes' => $edits && $gap->kind === 'missing' ? Drawings::namesakes($project, $gap) : collect(),
            ...$gap->isShortage() && $user->editsRequests() && ! $project->isTender() && ! $project->isClosed() ? $this->order($check, $gap, $user) : ['asks' => false, 'isAsked' => false],
        ]);
    }

    /** What the drawings need more than the estimate has can be asked for from here, but not again and again. */
    private function order(DrawingCheck $check, Gap $gap, User $user): array
    {
        $item = $gap->line;
        $isAsked = false;
        if ($gap->isOutside()) {
            // Asked for already, by whoever it was. What has been cancelled can be asked for once more, and it stays the same material.
            $known = ExtraMaterial::visibleTo($user)->with('site')->whereKey($check->materials($gap)->map(fn (ExtraMaterial $material) => $material->id)->all())->orderByDesc('id')->get()
                ->sortByDesc(fn (ExtraMaterial $material) => $gap->isIn($material->unit));
            $asked = ExtraMaterial::wanted(withDrafts: true)->findMany($known->modelKeys());
            $item = $known->first(fn (ExtraMaterial $material) => $asked->contains($material)) ?? $known->first(fn (ExtraMaterial $material) => $gap->isIn($material->unit));
            $isAsked = $item !== null && $asked->contains($item);
        }
        // Square metres have been asked for, and now it is rolls: how much of them is there already, only a person can say.
        $isOther = $item !== null && ! $gap->isIn($item->unit);
        [$need, $left, $isTogether] = $isOther ? [null, BigDecimal::zero(), false] : Supply::lacking($gap, $item, $check);

        return ['asks' => true, 'item' => $item, 'isAsked' => $isAsked, 'isOther' => $isOther, 'need' => $need, 'left' => $left, 'isTogether' => $isTogether];
    }

    private function inWork(Request $request, int $id): Project
    {
        return $this->mustBeInWork($this->project($request, $id, tenders: true));
    }

    /** What is decided must be about the numbers that the person has looked at. */
    private function seen(Request $request): Closure
    {
        return function (Gap $gap) use ($request): void {
            if ($request->input('version') !== $gap->mark()) {
                throw ValidationException::withMessages(['project' => 'Siz baxarkən rəqəmlər dəyişib və ya başqa əməkdaş qərar yazıb. Səhifə yenilənib: yoxlayın və yenidən saxlayın.']);
            }
        };
    }

    public function decide(Request $request, int $id, string $ref)
    {
        $project = $this->inWork($request, $id);
        // A day that has already passed may stay as it is, but nobody sets a new one in the past.
        $day = $request->input('due_on') === $this->gap($project, $ref)->last()?->due_on?->format('Y-m-d') ? '' : '|after_or_equal:today';
        $data = $request->validate([
            'decision' => ['required', Rule::in(array_keys(Difference::DECISIONS))],
            'responsible_id' => ['required', 'integer', Rule::in(Tasks::people($project, 'checksDrawings')->modelKeys())],
            'due_on' => 'nullable|required_if:decision,'.Difference::OPEN.'|'.self::DAY.$day,
            'comment' => 'nullable|string|max:1000',
            'cost' => ['nullable', new Amount(allowZero: true, scale: 2)],
        ], [
            'decision.required' => 'Qərarı seçin.', 'responsible_id.required' => 'Məsul şəxsi seçin.', 'responsible_id.in' => 'Bu əməkdaş layihədə deyil. Siyahıdan başqasını seçin.',
            'due_on.required_if' => 'Hansı tarixə qədər dəqiqləşdirilməlidir? Yazın.', 'due_on.after_or_equal' => 'Son tarix bugündən əvvəl ola bilməz.',
        ]);
        $data = ['decision' => $data['decision'], 'responsible_id' => (int) $data['responsible_id'], 'due_on' => $data['due_on'] ?? null, 'comment' => $data['comment'] ?? null, 'cost' => isset($data['cost']) ? (string) Amount::parse($data['cost'])->toScale(2) : null];
        if (! $request->user()->seesCosts()) {
            unset($data['cost']);
        }
        $new = $this->drawings->decide($project, $ref, $data, $request->user(), $this->seen($request));

        return redirect()->route('gaps.show', [$id, $ref])->with(...$new ? ['success', $data['decision'] === Difference::OPEN ? 'Sual açıq qalır. Məsul şəxs bildiriş alacaq.' : 'Qərar yazıldı.'] : ['warning', 'Bu qərar artıq yazılıb, təkrar yazılmadı.']);
    }

    /** So many units of the drawing make so many units of the estimate. */
    public function convert(Request $request, int $id, string $ref)
    {
        $project = $this->inWork($request, $id);
        $gap = $this->gap($project, $ref);
        $rules = $texts = [];
        foreach ($gap->units() as $index => [$unit]) {
            foreach (['per' => $unit, 'factor' => $gap->unit()] as $field => $in) {
                $rules["lines.{$index}.{$field}"] = ['required', new Amount(scale: 6, below: '100000000')];
                $texts["lines.{$index}.{$field}.required"] = "Neçə {$in}? Rəqəm yazın.";
            }
        }
        $typed = $request->validate(['lines' => 'required|array', ...$rules], $texts)['lines'];
        $factors = array_map(fn (int $index) => array_map(fn (string $field) => (string) Amount::parse($typed[$index][$field]), ['per' => 'per', 'factor' => 'factor']), array_keys($gap->units()));
        $new = $this->drawings->convert($project, $ref, $factors, $this->seen($request));

        return redirect()->route('gaps.show', [$id, $ref])->with(...$new ? ['success', 'Vahid təsdiqləndi. İndi həcmlər müqayisə olunur.'] : ['warning', 'Bu vahid artıq təsdiqlənib, təkrar yazılmadı.']);
    }

    /** What the estimate does not seem to have may stand there under another name, or be a part of another work. */
    public function pick(Request $request, int $id, string $ref)
    {
        $project = $this->inWork($request, $id);
        $gap = $this->gap($project, $ref);
        $back = route('gaps.show', [$id, $gap->ref]);
        if (! $gap->isOutside()) {
            return redirect($back);
        }
        if ($line = $this->word($request, 'movqe')) {
            return view('check.link', ['project' => $project, 'gap' => $gap, 'line' => $this->workOf($project, $line)]);
        }

        return $this->pickWork($request, $project, ['title' => 'Smetada tap', 'intro' => "“{$gap->name()}” smetada ".($gap->isFromVisit() ? '' : 'hansı mövqedir və ya ').'hansı işin tərkibindədir? Tapın və üzərinə basın.', 'back' => $back, 'backText' => $gap->title()]);
    }

    public function link(Request $request, int $id, string $ref)
    {
        $project = $this->inWork($request, $id);
        $line = $this->workOf($project, $request->input('movqe'));
        $data = $request->validate(['way' => 'required|in:same,part', 'ticked' => 'required|array', 'ticked.*' => 'integer'], ['ticked.required' => 'Ən azı bir həcmi seçin.']);
        $part = $data['way'] === 'part';
        $now = $this->drawings->link($project, $ref, $line, $part, array_map(intval(...), $data['ticked']), $request->user(), $this->seen($request));

        return redirect()->route('gaps.show', [$id, $now])->with('success', $part ? "Təsdiqləndi: {$line->code()} işinin tərkibindədir, ikinci dəfə xərc yazılmır." : "Təsdiqləndi: bu, {$line->code()} mövqeyidir. Həcmlər müqayisə olundu.");
    }
}
