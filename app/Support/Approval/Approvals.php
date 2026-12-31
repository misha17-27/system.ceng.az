<?php

namespace App\Support\Approval;

use App\Models\Approval;
use App\Models\ApprovalItem;
use App\Models\ApprovalOption;
use App\Models\Attachment;
use App\Models\ChangeLine;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\Project;
use App\Models\User;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Schedule\Schedule;
use App\Support\Schedule\WorkMaterial;
use App\Support\Supply\Items;
use App\Support\Supply\Supply;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** A question to the customer, from the first draft to the answer, and from there to the next version. */
class Approvals
{
    /** So many days the customer has if no schedule says more. */
    private const DAYS = 7;

    /**
     * One product is asked about for all positions that it is for: the same tiles may go into ten buildings.
     *
     * @param  list<array{EstimateLine|ExtraMaterial|array, string}>  $positions  with the quantity. An array describes a new material outside the estimate
     */
    public function ask(Project $project, User $user, array $about, array $positions, array $product): Approval
    {
        $isNew = fn (array $position) => is_array($position[0]);

        return $project->exclusively(function () use ($project, $user, $about, $positions, $product, $isNew) {
            if ($known = Approval::firstWhere('form_key', $about['form_key'])) {
                return $known;
            }
            foreach (array_filter($positions, $isNew) as [$new]) {
                Items::mustBeNew($project, $user, $new);
            }
            $positions = array_map(fn (array $position) => $isNew($position) ? [ExtraMaterial::create([...$position[0], 'project_id' => $project->id, 'user_id' => $user->id]), $position[1]] : $position, $positions);
            $this->mustBeFree($project, array_column($positions, 0));
            $approval = Approval::create([...$about, 'project_id' => $project->id, 'number' => 1 + (int) Approval::where('project_id', $project->id)->max('number'), 'version' => 1, 'status' => 'draft', 'user_id' => $user->id]);
            $this->writeItems($approval, $positions);
            $approval->options()->create($product);
            journal("{$approval->title()} yazıldı: {$approval->name()}", $project);

            return $approval;
        });
    }

    /**
     * Which of these are asked about already, and where that goes on.
     *
     * @param  iterable<EstimateLine|ExtraMaterial>  $items
     * @return array<string, Approval> by position
     */
    public static function taken(Project $project, iterable $items, ?int $exceptNumber = null): array
    {
        $refs = collect($items)->map(fn (EstimateLine|ExtraMaterial $item) => $item->ref())->unique()->values()->all();
        $rows = ApprovalItem::with('approval')->whereIn('approval_id', Approval::living()->where('project_id', $project->id)->when($exceptNumber, fn ($query) => $query->where('number', '!=', $exceptNumber))->select('id'));

        return $refs ? $rows->tap(fn ($query) => Supply::only($query->getQuery(), 'approval_items', $refs))->get()->mapWithKeys(fn (ApprovalItem $row) => [$row->ref() => $row->approval])->all() : [];
    }

    private function mustBeFree(Project $project, array $items, ?int $exceptNumber = null): void
    {
        $taken = self::taken($project, $items, $exceptNumber);
        $items = collect($items);
        foreach ($taken as $ref => $approval) {
            $item = $items->first(fn (EstimateLine|ExtraMaterial $item) => $item->ref() === (string) $ref);
            throw ValidationException::withMessages(['lines' => "{$item->code()}: bu material üzrə sorğu artıq var, № {$approval->number}. Davamını orada yazın."]);
        }
        if ($items->map(fn (EstimateLine|ExtraMaterial $item) => Text::plain($item->unit))->unique()->count() > 1) {
            throw ValidationException::withMessages(['lines' => 'Bir sorğuda yalnız eyni ölçü vahidi olan materiallar ola bilər.']);
        }
    }

    /** @param list<array{EstimateLine|ExtraMaterial, string}> $positions */
    private function writeItems(Approval $approval, array $positions): void
    {
        $approval->items()->delete();
        foreach (collect($positions)->unique(fn (array $position) => $position[0]->ref()) as [$item, $quantity]) {
            $row = new ApprovalItem(['quantity' => $quantity]);
            $row->approval_id = $approval->id;
            $row->setItem($item)->save();
        }
    }

    /** Several people prepare it, and it may have been sent in the meantime. */
    private function editing(Approval $approval, User $user, callable $work): mixed
    {
        return $approval->project->exclusively(function () use ($approval, $user, $work) {
            if (! $approval->refresh()->canBeEditedBy($user)) {
                throw ValidationException::withMessages(['project' => "{$approval->title()}: vəziyyəti “".Approval::STATUSES[$approval->status].'”. Onu indi dəyişmək olmaz.']);
            }

            return $work();
        }, warns: false);
    }

    /** @param callable $unchanged refuses if someone else has saved it in the meantime */
    public function change(Approval $approval, User $user, array $about, array $positions, array $product, callable $unchanged): void
    {
        $this->editing($approval, $user, function () use ($approval, $about, $positions, $product, $unchanged) {
            $said = fn (iterable $positions) => collect($positions)->map(fn (array $one) => [$one[0]->ref(), (string) decimal($one[1])])->unique(0)->sort()->values()->all();
            $now = $approval->items()->with(ApprovalItem::ITEM)->get()->map(fn (ApprovalItem $one) => [$one->item(), $one->quantity]);
            // The second press finds it done.
            if (is_written($approval, $about) && is_written($approval->options()->first(), $product) && $said($positions) === $said($now)) {
                return;
            }
            $unchanged();
            Project::mustWarn();
            $this->mustBeFree($approval->project, array_column($positions, 0), $approval->number);
            $approval->update($about);
            $this->writeItems($approval, $positions);
            $approval->options()->first()->update($product);
        });
    }

    /**
     * One more product to choose from, or another text about one that is there.
     *
     * @param  ?callable  $unchanged  refuses if someone else has saved it in the meantime
     */
    public function saveOption(Approval $approval, User $user, ?ApprovalOption $option, array $product, ?callable $unchanged = null): ApprovalOption
    {
        return $this->editing($approval, $user, function () use ($approval, $option, $product, $unchanged) {
            if ($option) {
                $unchanged();
                $option->update($product);

                return $option;
            }
            if ($known = ApprovalOption::firstWhere('form_key', $product['form_key'])) {
                return $known;
            }
            if ($approval->options()->count() >= Approval::OPTIONS) {
                throw ValidationException::withMessages(['project' => 'Bir sorğuda ən çox '.Approval::OPTIONS.' variant ola bilər.']);
            }

            return $approval->options()->create($product);
        });
    }

    /** @param callable $unchanged refuses if someone else has changed the question in the meantime */
    public function dropOption(Approval $approval, User $user, ApprovalOption $option, callable $unchanged): void
    {
        $this->editing($approval, $user, function () use ($approval, $option, $unchanged) {
            $unchanged();
            if ($approval->options()->count() === 1) {
                throw ValidationException::withMessages(['project' => 'Sorğuda ən azı bir məhsul qalmalıdır. Onu dəyişmək üçün “Düzəliş et” düyməsini basın.']);
            }
            $this->remove($option);
        });
    }

    private function remove(ApprovalOption $option): void
    {
        $option->attachments()->get()->each->delete();
        $option->delete();
    }

    /**
     * @param  list<array{name: string, content: string}>  $photos  made small already, see App\Support\Photo
     * @param  list<UploadedFile>  $papers
     * @return int how many were new
     */
    public function attach(Approval $approval, User $user, ApprovalOption $option, array $photos, array $papers): int
    {
        return $this->editing($approval, $user, fn () => Attachment::keepAll($photos, $papers, $option->setRelation('approval', $approval), $user, ApprovalOption::FILES, 'Bir məhsulda'));
    }

    public function detach(Approval $approval, User $user, Attachment $file): void
    {
        $this->editing($approval, $user, fn () => $file->delete());
    }

    /**
     * A question that nobody outside has seen leaves nothing behind.
     *
     * @param  callable  $unchanged  refuses if someone else has changed it since the page was opened
     */
    public function drop(Approval $approval, User $user, callable $unchanged): void
    {
        $this->editing($approval, $user, function () use ($approval, $unchanged) {
            $unchanged();
            $extras = $approval->items()->with('extraMaterial')->get()->pluck('extraMaterial')->filter();
            $approval->options()->get()->each(fn (ApprovalOption $option) => $this->remove($option));
            Project::mustWarn();
            Notices::forget("approval:{$approval->id}");
            $approval->delete();
            $extras->each->dropIfUnused();
            journal("{$approval->title()}: qaralama silindi", $approval->project);
        });
    }

    /** For the manager, who looks at what the customer will see. */
    public function handIn(Approval $approval, User $user): void
    {
        $this->editing($approval, $user, function () use ($approval, $user) {
            if ($approval->status !== 'draft') {
                return;
            }
            $this->mustBeReady($approval);
            $approval->forceFill(['status' => 'check', 'return_reason' => null])->save();
            Notices::settle("approval:{$approval->id}", 'approval_back');
            journal("{$approval->title()} yoxlamaya verildi", $approval->project);
            Notices::tell('approval_check', "approval:{$approval->id}", $approval->project, $approval->project->inCharge(Role::Manager), "{$approval->title()}: {$approval->name()}, {$user->full_name}");
        });
    }

    /** Not by its name alone: the customer must know what exactly is meant, and still have time to answer. */
    private function mustBeReady(Approval $approval): void
    {
        foreach ($approval->load('options.attachments')->options as $at => $option) {
            if ($option->facts() === [] && $option->attachments->isEmpty()) {
                // They often have one name, so it is told which of them is meant, as the page calls it.
                $which = $approval->options->count() === 1 ? '' : ($at === 0 ? 'Bizim təklifimiz, ' : 'Variant '.($at + 1).', ');
                throw ValidationException::withMessages(['project' => "{$which}“{$option->name}”: hansı məhsul olduğu bilinmir. Markasını, modelini və ya texniki göstəricilərini yazın, ya da foto əlavə edin."]);
            }
        }
        if ($approval->decide_by->isBefore(today())) {
            throw ValidationException::withMessages(['project' => 'Qərar üçün son tarix keçib. “Düzəliş et” düyməsini basın və yeni tarix yazın.']);
        }
    }

    public function giveBack(Approval $approval, string $reason): void
    {
        $approval->project->exclusively(function () use ($approval, $reason) {
            if ($approval->refresh()->status !== 'check') {
                throw ValidationException::withMessages(['project' => 'Bu sorğu artıq yoxlamada deyil: '.Approval::STATUSES[$approval->status].'.']);
            }
            $approval->forceFill(['status' => 'draft', 'return_reason' => $reason])->save();
            Notices::settle("approval:{$approval->id}", 'approval_check');
            Notices::tell('approval_back', "approval:{$approval->id}", $approval->project, [$approval->user, ...$approval->project->inCharge(Role::Buyer)], "{$approval->title()}: {$reason}");
            journal("{$approval->title()} düzəlişə qaytarıldı: {$reason}", $approval->project);
        }, warns: false);
    }

    /**
     * From now on it does not change any more, and the representatives are reminded of it, see Notices::warnings().
     *
     * @param  callable  $unchanged  refuses if someone else has changed it since the page was opened
     */
    public function send(Approval $approval, User $user, callable $unchanged): void
    {
        $approval->project->exclusively(function () use ($approval, $user, $unchanged) {
            if ($approval->refresh()->isWaiting()) {
                return;
            }
            if (! $approval->isInside()) {
                throw ValidationException::withMessages(['project' => 'Sorğunun vəziyyəti: '.Approval::STATUSES[$approval->status].'. Onu indi göndərmək olmaz.']);
            }
            $unchanged();
            $this->mustBeReady($approval);
            $approval->forceFill(['status' => 'sent', 'return_reason' => null, 'sent_by' => $user->id, 'sent_at' => now()])->save();
            Notices::settle("approval:{$approval->id}");
            journal("{$approval->title()} sifarişçiyə göndərildi: {$approval->name()}", $approval->project);
        });
    }

    /** The first time that the customer opens it. The manager, who may have to ask by phone, is reminded in other words from then on. */
    public function seen(Approval $approval, User $user): void
    {
        if ($approval->isWaiting() && $approval->seen_at === null && ! $approval->project->isClosed()) {
            $approval->project->exclusively(fn () => Approval::whereKey($approval->id)->where('status', 'sent')->whereNull('seen_at')->update(['seen_by' => $user->id, 'seen_at' => now()]));
        }
        Notices::seen($user, $approval->subject());
    }

    /**
     * What the customer says, by the representative or on paper.
     *
     * @param  ?int  $option  which product, if they agree
     * @param  ?array{decided_name: string, decided_on: string}  $paper  who has signed it, and when
     * @param  list<UploadedFile>  $files  the paper itself
     * @return bool false if this very person has said the same already
     */
    public function answer(Approval $approval, User $user, string $answer, ?int $option, ?string $comment, ?array $paper = null, array $files = []): bool
    {
        return $approval->project->exclusively(function () use ($approval, $user, $answer, $option, $comment, $paper, $files) {
            $approval->refresh();
            $chosen = $answer === 'approved' ? $approval->options()->find($option) : null;
            if (! $approval->isWaiting()) {
                if ($this->isRepeated($approval, $user, $answer, $chosen, $comment, $paper)) {
                    return false;
                }
                throw ValidationException::withMessages(['project' => $approval->status === 'cancelled' ? 'Bu sorğu ləğv edilib, cavab lazım deyil.'
                    : 'Bu sorğuya artıq cavab verilib. '.Approval::STATUSES[$approval->status].($approval->status === 'approved' ? ": {$approval->name()}" : '').'. '.($paper ? 'Səhvdirsə, onu ləğv edin və yeni versiya hazırlayın.' : 'Səhvdirsə, şirkətə xəbər verin.')]);
            }
            if ($answer === 'approved' && ! $chosen) {
                throw ValidationException::withMessages(['option' => 'Hansı məhsulu təsdiq edirsiniz? Seçin.']);
            }
            $chosen?->forceFill(['is_chosen' => true])->save();
            $approval->forceFill(['status' => $answer, 'answer' => $answer, 'comment' => $comment, 'decided_by' => $user->id, 'decided_at' => now(), ...$paper ?? []])->save();
            foreach ($files as $file) {
                Attachment::keep($file, $approval, $user);
            }
            $approval->unsetRelation('options')->load('decider');
            $said = Approval::STATUSES[$answer].($chosen ? ": {$chosen->label()}" : '').($comment ? ". {$comment}" : '');
            $people = [...$approval->project->inCharge(Role::Manager), ...$approval->project->inCharge(Role::Buyer), ...array_filter([$approval->user, $approval->sender])];
            Notices::tell('approval_answer', "approval:{$approval->id}", $approval->project, $people, "{$approval->title()}. {$said}");
            journal("{$approval->title()}: {$said} ({$approval->decidedText()})", $approval->project);

            return true;
        });
    }

    /** The button was pressed twice. The same word about another product or with another comment is another answer: whoever goes back to correct the choice has to know which one is recorded. */
    private function isRepeated(Approval $approval, User $user, string $answer, ?ApprovalOption $chosen, ?string $comment, ?array $paper): bool
    {
        return $approval->status === $answer && $approval->decided_by === $user->id && $approval->comment === $comment && ($answer !== 'approved' || $chosen?->is_chosen)
            && (! $paper || [$approval->decided_name, $approval->decided_on->format('Y-m-d')] === [$paper['decided_name'], $paper['decided_on']]);
    }

    /**
     * What was agreed to before it is not in force again: a question that has been answered closes the one before it.
     *
     * @param  ?string  $seen  the status that stood on the page, null if nobody has seen any
     */
    public function cancel(Approval $approval, string $reason, ?string $seen = null): void
    {
        $approval->project->exclusively(function () use ($approval, $reason, $seen) {
            if ($approval->refresh()->isInside() || $approval->status === 'cancelled') {
                // Its page has no such button any more, so the text stands at the top.
                throw ValidationException::withMessages(['project' => 'Bunu ləğv etmək olmur, vəziyyəti: '.Approval::STATUSES[$approval->status].'.']);
            }
            if ($seen !== null && $seen !== $approval->status) {
                throw ValidationException::withMessages(['reason' => 'Bu arada sifarişçi cavab verib: '.Approval::STATUSES[$approval->status].'. Yuxarıda qərara baxın, lazımdırsa, yenidən basın.']);
            }
            $approval->forceFill(['status' => 'cancelled', 'cancel_reason' => $reason])->save();
            Notices::tell('approval_answer', "approval:{$approval->id}", $approval->project, [...$approval->project->inCharge(Role::Buyer), ...$approval->project->inCharge(Role::Manager)], "{$approval->title()}: ".Approval::STATUSES['cancelled'].". {$reason}");
            journal("{$approval->title()} ləğv edildi: {$reason}", $approval->project);
        });
    }

    /** In a closed project the customer cannot answer any more. Called inside the closing: a new version of the question is sent once the project is open again. */
    public static function close(Project $project): void
    {
        $open = Approval::where('project_id', $project->id)->where('status', 'sent')->orderBy('id')->get();
        if ($open->isNotEmpty()) {
            Approval::whereKey($open->modelKeys())->update(['status' => 'cancelled', 'cancel_reason' => 'Layihə bağlanıb']);
            journal($open->map(fn (Approval $approval) => "{$approval->title()} ləğv edildi")->implode('; ').': Layihə bağlanıb', $project);
        }
    }

    /** Another product, another quantity or another price is another question. It begins with what the last one said. */
    public function renew(Approval $approval, User $user): Approval
    {
        $project = $approval->project;

        return $project->exclusively(function () use ($project, $approval, $user) {
            $last = $approval->versions()->first();
            // A colleague was quicker, or the button was pressed twice.
            if ($last->isInside()) {
                return $last;
            }
            if ($last->isWaiting()) {
                throw ValidationException::withMessages(['project' => "{$last->title()} hələ cavab gözləyir. Dəyişiklik lazımdırsa, əvvəlcə onu ləğv edin."]);
            }
            $items = $last->items()->with(ApprovalItem::ITEM)->get()->reject(fn (ApprovalItem $row) => $row->item() instanceof EstimateLine && $row->item()->kind === 'work');
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['project' => 'Smetada bu mövqe indi materialsız işdir, ona görə sifarişçidən soruşulmur.']);
            }
            $taken = self::taken($project, $items->map(fn (ApprovalItem $row) => $row->item()), $last->number);
            $items = $items->reject(fn (ApprovalItem $row) => isset($taken[$row->ref()]));
            if ($items->isEmpty()) {
                throw ValidationException::withMessages(['project' => 'Bu material üzrə sorğu artıq var, № '.reset($taken)->number.'. Davamını orada yazın.']);
            }
            $positions = $this->positions($project, $items);
            $this->mustBeFree($project, array_column($positions, 0), $last->number);
            $next = Approval::create([
                'project_id' => $project->id, 'number' => $last->number, 'version' => $last->version + 1, 'status' => 'draft', 'user_id' => $user->id, 'effect' => $last->effect, 'note' => $last->note,
                'decide_by' => self::deadline(self::needOf($project, collect($positions)->pluck(0))),
            ]);
            $this->writeItems($next, $positions);
            // What the customer has chosen comes first now.
            foreach ($last->options()->with('attachments')->get()->sortByDesc('is_chosen') as $option) {
                $copy = $next->options()->create($option->only(['name', 'brand', 'model', 'spec', 'colour', 'size', 'price']));
                $option->attachments->each(fn (Attachment $file) => $file->copyTo($copy));
            }
            journal("{$next->title()} başlandı: {$next->name()}", $project);

            return $next;
        });
    }

    /**
     * What the next version asks about: what the last one did, and as much of it as is needed today.
     *
     * @param  Collection<int, ApprovalItem>  $rows  of the last version, not none
     * @return list<array{EstimateLine|ExtraMaterial, string}>
     */
    private function positions(Project $project, Collection $rows): array
    {
        $rows = $rows->keyBy(fn (ApprovalItem $row) => $row->ref());
        $others = array_diff(Clearance::meant($project, $rows->values()->toBase())[$rows->first()->approval_id], array_map(strval(...), $rows->keys()->all()));
        // A change of the contract has given a part of it a line of its own. That part stands in the former quantity already.
        $parts = $others ? Items::many($project, $others)->toBase()->reject(fn (EstimateLine $line) => $line->isRemoved() || $line->kind === 'work')->values() : collect();
        $origins = $parts->isEmpty() ? [] : ChangeLine::origins([$project->id]);
        $moved = [];
        foreach ($parts as $line) {
            for ($from = $line->ref(); isset($origins[$from]) && ! $rows->has($from); $from = $origins[$from]);
            $moved[$from] = ($moved[$from] ?? BigDecimal::zero())->plus($line->plan());
        }
        $positions = $gone = [];
        foreach ($rows as $ref => $row) {
            [$item, $rest] = [$row->item(), BigDecimal::of($row->quantity)->minus($moved[$ref] ?? 0)];
            // The estimate may have got more of it since, and before the customer has agreed to that nobody can order it.
            $rest = $item instanceof EstimateLine ? BigDecimal::max($rest, $item->plan()) : $rest;
            if ($item instanceof EstimateLine && $item->isRemoved()) {
                $gone[] = [$item, (string) $rest];
            } elseif ($rest->isPositive()) {
                $positions[] = [$item, (string) $rest];
            }
        }

        // What has left the estimate is not asked about any more, unless there is nothing else: then the site still needs that very material.
        return [...$positions, ...$parts->map(fn (EstimateLine $line) => [$line, (string) $line->plan()])->all()] ?: $gone;
    }

    /**
     * The work that waits for the answer first. What has been bought already waits for none.
     *
     * @param  Collection<int, EstimateLine|ExtraMaterial>  $items
     */
    public static function needOf(Project $project, Collection $items): ?WorkMaterial
    {
        return Schedule::needsIn($project, $items->values())->filter(fn (WorkMaterial $need) => $need->missing->isPositive())->sortBy(fn (WorkMaterial $need) => $need->decideBy())->first();
    }

    /** When the answer has to be here so that the material comes in time. */
    public static function deadline(?WorkMaterial $need): Carbon
    {
        return $need ? today()->addDay()->max($need->decideBy()) : today()->addDays(self::DAYS);
    }
}
