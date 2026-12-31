<?php

namespace App\Support\Change;

use App\Models\Attachment;
use App\Models\Change;
use App\Models\ChangeAnswer;
use App\Models\ChangeLine;
use App\Models\ChangeTask;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\ExtraMaterial;
use App\Models\ImportDraft;
use App\Models\Project;
use App\Models\ScheduleTask;
use App\Models\User;
use App\Support\Estimate\EstimateChanges;
use App\Support\Estimate\Estimates;
use App\Support\Files;
use App\Support\Notices;
use App\Support\Role;
use App\Support\Schedule\Planning;
use App\Support\Schedule\Workdays;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A request to change the contract, from the day when somebody asks for something else until it comes into force, is refused or taken back.
 * Every action reads the request again after the project is locked: the customer, the director and those who count may all press something at the same moment.
 */
class Changes
{
    /** Where there is no contract, there is nothing to change: until then the estimate itself is edited. */
    public const UNSIGNED = 'Əvvəlcə müqaviləni yazın.';

    /** The customer has got a sheet, or has to get one first. */
    public const UNANSWERED = 'Sifarişçi hələ razılıq verməyib. Bu dəyişiklik yalnız onun razılığı ilə qüvvəyə minir.';

    /** Whoever decides has looked at other numbers. */
    public const MOVED = 'Siz baxarkən rəqəmlər dəyişib. Səhifə yenilənib: yoxlayın və düyməni yenidən basın.';

    /** There is nothing to ask the customer for: the answer is here, or the contract stays as it is. */
    public const AGREED = 'Sifarişçi buna artıq razılıq verib.';

    public const UNASKED = 'Müqavilənin məbləği və müddəti dəyişmir, ona görə sifarişçidən soruşulmur.';

    /** An answer that was not given in the cabinet is only as good as the paper that shows it. */
    public const PAPERLESS = 'Sifarişçinin cavabı yazılan sənədi əlavə edin: imzalı vərəq, məktub və ya mesajın şəkli.';

    /** And it is an answer to the numbers that were signed, not to those that somebody has written since. */
    public const OUTDATED = 'Siz baxarkən rəqəmlər dəyişib. Sifarişçi indi burada yazılan rəqəmlərə cavab veribsə, düyməni yenidən basın.';

    public function __construct(private Planning $planning) {}

    /**
     * @param  array  $about  what is to be done otherwise, who has asked for it, where, how much of it is done already, and where it was opened from
     * @param  list<array{name: string, content: string}>  $photos  made small already, see App\Support\Photo
     * @param  list<UploadedFile>  $papers
     * @param  list<array{?EstimateLine, array}>  $rows  what is known already where it was opened, as put() takes it. The system writes that and not the person, so the foreman may open it too, and a price may still be missing
     * @return Change also the one that is known already: the form was sent twice, or a colleague has opened it from the same place
     */
    public function open(Project $project, User $user, array $about, array $photos = [], array $papers = [], array $rows = []): Change
    {
        return $project->exclusively(function () use ($project, $user, $about, $photos, $papers, $rows) {
            if ($known = Change::firstWhere('form_key', $about['form_key']) ?? self::known($project, [$about['source'] ?? null])->first()) {
                return $known;
            }
            if ($project->contract()->doesntExist()) {
                throw ValidationException::withMessages(['project' => self::UNSIGNED]);
            }
            $change = self::begin($project, $user, $about);
            Attachment::keepAll($photos, $papers, $change, $user, Change::FILES, 'Bir sorğuda');
            self::mustShowWork($change);
            journal("{$change->title()} yazıldı: {$change->what}", $project);
            foreach ($rows as [$line, $said]) {
                $line ? $this->putKnown($change, $line, $said, fn () => null, isTyped: false) : $this->putNew($change, null, ['form_key' => (string) Str::uuid(), ...$said], fn () => null, isTyped: false);
            }
            $this->hand($change, self::counting($project), "{$change->title()}: {$change->what}");

            return $change;
        }, warns: false);
    }

    private static function begin(Project $project, User $user, array $about): Change
    {
        return Change::create([...$about, 'project_id' => $project->id, 'number' => 1 + (int) Change::where('project_id', $project->id)->max('number'), 'user_id' => $user->id])->setRelation('project', $project);
    }

    /**
     * A corrected file of an estimate after the contract: what it changes in what was signed becomes a request, and the file itself is gone, see ChangeFile. There may be thousands of rows, so they are written together, and the journal says how many.
     *
     * @param  array{what: string, asked_by: string, form_key: string}  $about
     * @param  callable(EstimateChanges): void  $unchanged  refuses if it is not the comparison the person has looked at
     * @return ?Change also the one that the first press of the button has made. Null if the file is gone and nothing has come of it
     */
    public function fromFile(Estimate $estimate, ImportDraft $draft, User $user, array $about, callable $unchanged): ?Change
    {
        return $estimate->project->exclusively(function () use ($estimate, $draft, $user, $about, $unchanged) {
            if ($known = Change::firstWhere('form_key', $about['form_key'])) {
                return $known;
            }
            if (! $draft = ImportDraft::find($draft->id)) {
                return null;
            }
            $changes = new EstimateChanges($estimate->refresh(), $draft);
            $unchanged($changes);
            if (! $changes->needsRequest()) {
                throw ValidationException::withMessages(['project' => 'Bu fayl müqavilədə heç nəyi dəyişmir.']);
            }
            if ($problem = $changes->problems()[0] ?? null) {
                throw ValidationException::withMessages(['project' => $problem]);
            }
            if ($open = ChangeFile::known($estimate)) {
                throw ValidationException::withMessages(['project' => "Bu smetanın faylından açılan sorğu hələ həll olunmayıb: {$open->title()}. Fərqləri orada düzəldin və ya əvvəlcə onu geri götürün."]);
            }
            $file = new ChangeFile($changes);
            $sites = Estimates::build($changes);
            if ($new = array_keys($changes->newSites())) {
                // What was for the only building may have to be shared from now on, see Projects::addSite().
                Project::mustWarn();
            }
            [$project, $place] = [$estimate->project, $file->place()];
            $change = self::begin($project, $user, [...$about, 'source' => ChangeFile::source($estimate), 'site_id' => $place === null ? null : $sites[$place]]);
            $empty = array_fill_keys((new ChangeLine)->getFillable(), null);
            $rows = array_map(fn (ChangeLine $row) => array_replace($empty, $row->getAttributes(), ['change_id' => $change->id, 'site_id' => $row->estimateLine ? null : $sites[$row->site->code], 'created_at' => now(), 'updated_at' => now()]), $file->rows);
            foreach (array_chunk($rows, 200) as $chunk) {
                ChangeLine::insert($chunk);
            }
            ImportDraft::whereKey($draft->id)->delete();
            Files::remove([$draft->file]);
            journal("{$change->title()} yazıldı: {$change->what}", $project);
            journal("{$change->title()}: smeta {$estimate->number} faylından ".count($rows).' mövqe götürüldü'.($new ? '. Yeni bina: '.implode(', ', $new) : ''), $project);
            $this->hand($change, self::counting($project), "{$change->title()}: {$change->what}");

            return $change;
        }, warns: false);
    }

    /**
     * The open request that was written about each of these. Nobody has to write a second one.
     *
     * @param  array<?string>  $sources  see the column in the table of changes
     * @return Collection<string, Change> by source
     */
    public static function known(Project $project, array $sources): Collection
    {
        $sources = array_values(array_unique(array_filter($sources)));

        return $sources === [] ? collect() : Change::open()->where('project_id', $project->id)->whereIn('source', $sources)->get()->toBase()->keyBy('source');
    }

    /**
     * What is still open in each of these projects. Only what is with the director or with the customer has numbers that somebody stands behind, of the others there is a count.
     *
     * @param  list<int>  $projectIds  all of one page
     * @return array<int, object{sum: BigDecimal, days: int, decided: int, asked: int, counting: int}> by project: "decided" and "asked" wait for the director and for the customer. Projects without any are missing
     */
    public static function waiting(array $projectIds): array
    {
        $open = $projectIds === [] ? collect() : Change::open()->whereIntegerInRaw('project_id', $projectIds)->toBase()->get(['id', 'project_id', 'status', 'amount', 'days']);
        $sums = ChangeSums::amounts($open->where('status', '!=', 'counting'));

        return $open->groupBy('project_id')->map(function (Collection $changes) use ($sums) {
            $counted = $changes->where('status', '!=', 'counting');

            return (object) [
                'sum' => $counted->reduce(fn (BigDecimal $sum, object $change) => $sum->plus($sums[$change->id]), BigDecimal::zero()->toScale(2)), 'days' => (int) $counted->sum('days'),
                'decided' => $changes->where('status', 'deciding')->count(), 'asked' => $changes->where('status', 'asked')->count(), 'counting' => $changes->where('status', 'counting')->count(),
            ];
        })->all();
    }

    /** @return list<string> what waiting() has found for one project, as this person may read it: the sum, the days and the number of the requests that wait for a decision. Those that are still counted have neither */
    public static function inWords(object $waiting, User $user): array
    {
        $asked = $waiting->decided + $waiting->asked;

        return $asked === 0 ? [] : array_values(array_filter([
            $user->seesSale() && ! $waiting->sum->isZero() ? ($waiting->sum->isPositive() ? '+' : '').azn($waiting->sum).' AZN' : null,
            $waiting->days ? Change::inDays($waiting->days) : null, "qərar gözləyən sorğu: {$asked}",
        ]));
    }

    /** What happens to a request that is there. Most of it changes no warning, and what does says so, see Project::mustWarn(). */
    private function step(Change $change, callable $work): mixed
    {
        return $change->project->exclusively(function () use ($change, $work) {
            $change->refresh();

            return $work();
        }, warns: false);
    }

    /** A colleague was quicker, or the page is an old one. */
    private static function mustBe(Change $change, bool $isAllowed): void
    {
        if (! $isAllowed) {
            throw ValidationException::withMessages(['project' => $change->status === 'approved' ? 'Bu dəyişiklik artıq təsdiqlənib.' : "{$change->title()}, vəziyyəti: “".Change::STATUSES[$change->status].'”. Bunu indi etmək olmaz.']);
        }
    }

    /** What was done without anybody's consent has to be seen by whoever decides on it. */
    private static function mustShowWork(Change $change): void
    {
        if ($change->done_quantity !== null && $change->attachments()->doesntExist()) {
            throw ValidationException::withMessages(['files' => 'Görülən işin fotosunu və ya ölçü sənədini əlavə edin.']);
        }
    }

    /** @param callable $unchanged refuses if somebody else has changed it since the form was opened */
    public function describe(Change $change, User $user, array $about, array $photos, array $papers, callable $unchanged): void
    {
        $this->step($change, function () use ($change, $user, $about, $photos, $papers, $unchanged) {
            self::mustBe($change, $change->canBeDescribedBy($user));
            $unchanged();
            $change->update($about);
            Attachment::keepAll($photos, $papers, $change, $user, Change::FILES, 'Bir sorğuda');
            self::mustShowWork($change);
            if ($change->wasChanged()) {
                journal("{$change->title()} düzəldildi: {$change->what}", $change->project);
            }
        });
    }

    /**
     * @param  list<array{name: string, content: string}>  $photos
     * @param  list<UploadedFile>  $papers
     * @return int how many were new
     */
    public function attach(Change $change, User $user, array $photos, array $papers): int
    {
        return $this->step($change, function () use ($change, $user, $photos, $papers) {
            self::mustBe($change, $change->takesFilesFrom($user));

            return Attachment::keepAll($photos, $papers, $change, $user, Change::FILES, 'Bir sorğuda');
        });
    }

    public function detach(Change $change, User $user, Attachment $file): void
    {
        $this->step($change, function () use ($change, $user, $file) {
            self::mustBe($change, $change->canBeDescribedBy($user));
            if ($change->wasShown($file->refresh())) {
                throw ValidationException::withMessages(['files' => 'Bu faylı sifarişçi görüb, ona görə silmək olmaz.']);
            }
            $file->delete();
            self::mustShowWork($change);
        });
    }

    /**
     * What a person says about one line of the estimates: all its rows are written anew, see ChangeRows. Pressing the button twice changes nothing.
     *
     * @param  EstimateLine|ChangeLine|null  $about  a line that is there, or was there until it was taken out; a new line that stands in this request already; null: one more new line
     * @param  array  $said  about a line that is there: "quantity" (so much more, with a minus so much less, null: as it was), "price" (null: as it was), "isOut" (it is taken out). About one that is to come back: "quantity" and "price", both whole.
     *                       About a new one: "estimate_id", whatever ChangeLine::LINE names, "extra_material_id" if it was bought already, "form_key". Costs only from those who see them: what is missing here stays as it was
     * @param  callable(): void  $unchanged  refuses if a colleague has written something else about it since the form was opened
     * @return bool false if all this stood there already
     */
    public function put(Change $change, User $user, EstimateLine|ChangeLine|null $about, array $said, callable $unchanged): bool
    {
        return $this->step($change, function () use ($change, $user, $about, $said, $unchanged) {
            self::mustBe($change, $change->isCounting() && $user->countsChanges());

            return $about instanceof EstimateLine ? $this->putKnown($change, $about, $said, $unchanged) : $this->putNew($change, $about, $said, $unchanged);
        });
    }

    /** @param bool $isTyped false if the system writes it, see open() */
    private function putNew(Change $change, ?ChangeLine $about, array $said, callable $unchanged, bool $isTyped = true): bool
    {
        if ($about === null && $change->lines()->where('form_key', $said['form_key'])->exists()) {
            return false;
        }
        // The rows about a line that is there are written by putKnown() alone.
        if ($about && ! $about = $change->lines()->whereNull('estimate_line_id')->whereNull('from_line_id')->find($about->id)) {
            throw ValidationException::withMessages(['project' => 'Bu mövqe sorğudan artıq silinib.']);
        }
        $row = $about ?? new ChangeLine(['form_key' => $said['form_key'], 'what' => 'add']);
        $row->fill(Arr::only($said, ['estimate_id', 'extra_material_id', ...ChangeLine::LINE]));
        self::mustFit($row, $change->project);
        if ($row->isClean()) {
            return false;
        }
        if ($row->extra_material_id !== null && $change->lines()->where('extra_material_id', $row->extra_material_id)->whereKeyNot($row->id)->exists()) {
            throw ValidationException::withMessages(['name' => 'Bu material bu sorğuda artıq var. Həcmini və qiymətini orada düzəldin.']);
        }
        if ($about) {
            $unchanged();
        }
        $change->lines()->save($row);
        $this->recount($change, $isTyped ? fn (object $wrong) => $wrong->row->id === $row->id : null);
        journal("{$change->title()}: yeni mövqe yazıldı: {$row->name}, ".qty($row->quantity)." {$row->unit}", $change->project);

        return true;
    }

    /** Whatever the form says, nothing of another project gets into a new line. And what was bought already keeps the unit in which the orders and the stock count it. */
    private static function mustFit(ChangeLine $row, Project $project): void
    {
        $project->estimates()->findOrFail($row->estimate_id);
        $project->sites()->findOrFail($row->site_id);
        if ($row->extra_material_id !== null) {
            $row->unit = ExtraMaterial::where('project_id', $project->id)->findOrFail($row->extra_material_id)->unit;
            if ($row->kind === 'work') {
                throw ValidationException::withMessages(['kind' => 'Bu materialdır, onun növü “İş” ola bilməz.']);
            }
        }
    }

    /** About a line that the estimate has, or had. @param bool $isTyped false if the system writes it, see open() */
    private function putKnown(Change $change, EstimateLine $line, array $said, callable $unchanged, bool $isTyped = true): bool
    {
        $line->refresh();
        $known = self::rowsOf($change, $line->id)->get();
        $rows = ChangeRows::about($line, $said, ChangeCheck::done($change->project, [$line->id])[$line->id] ?? BigDecimal::zero());
        $same = fn (iterable $rows) => collect($rows)->map(fn (ChangeLine $row) => $row->only(['what', 'estimate_line_id', 'from_line_id', 'quantity', 'sale_price', 'was_price']))->values()->all();
        if ($same($known) === $same($rows)) {
            return false;
        }
        $unchanged();
        self::rowsOf($change, $line->id)->delete();
        $change->lines()->saveMany($rows);
        $this->recount($change, $isTyped ? fn (object $wrong) => in_array($line->id, $wrong->lines, true) : null, $line->id);
        $line->loadMissing('site');
        journal("{$change->title()}: {$line->code()} {$line->name}, ".implode(', ', array_map(fn (ChangeLine $row) => mb_strtolower(ChangeLine::KINDS[$row->what]).($row->what === 'remove' ? '' : ' '.qty($row->quantity)." {$row->unit}"), $rows)), $change->project);

        return true;
    }

    /** All that a request has about one line of the estimate, with the part that goes on with it at another price. */
    private static function rowsOf(Change $change, int $lineId): HasMany
    {
        return $change->lines()->where(fn (Builder $query) => $query->where('estimate_line_id', $lineId)->orWhere('from_line_id', $lineId));
    }

    /**
     * Other rows, another sum: what was typed instead of it was about the former ones, and so was what somebody has written down about the works of this line. And what cannot be done to a line is said at its form.
     *
     * @param  ?callable(object): bool  $isAbout  whether that is about what has just been typed, see ChangeCheck::wrong(). Null: nobody has typed anything
     */
    private function recount(Change $change, ?callable $isAbout, ?int $lineId = null): void
    {
        $change->forceFill(['amount' => null, 'amount_reason' => null])->save();
        if ($lineId !== null) {
            $change->tasks()->whereIn('task_id', ScheduleTask::where('estimate_line_id', $lineId)->select('id'))->delete();
        }
        foreach ($isAbout ? (new ChangeCheck($change))->wrong() : [] as $wrong) {
            // Where the price of a line is not known, the sum can still be typed.
            if ($isAbout($wrong) && ($wrong->field !== 'price' || $wrong->row->isNew())) {
                throw ValidationException::withMessages([$wrong->field => $wrong->text]);
            }
        }
    }

    /** With everything that the request says about the same line. The button may be pressed twice. */
    public function drop(Change $change, User $user, ChangeLine $row): void
    {
        $this->step($change, function () use ($change, $user, $row) {
            self::mustBe($change, $change->isCounting() && $user->countsChanges());
            if (! $row = $change->lines()->with(['estimateLine.site', 'site', 'extraMaterial'])->find($row->id)) {
                return;
            }
            $line = $row->estimate_line_id ?? $row->from_line_id;
            $line === null ? $row->delete() : self::rowsOf($change, $line)->delete();
            $row->extraMaterial?->dropIfUnused();
            $this->recount($change, null, $line);
            journal("{$change->title()}: {$row->title()} sorğudan çıxarıldı", $change->project);
        });
    }

    /**
     * The contract changes by another sum than its rows add up to: a discount, the VAT, a slip in the estimate. Both stay to be seen.
     *
     * @param  ?string  $amount  below zero the contract becomes smaller. Null, or just what the rows say: nothing is written
     * @return bool false if it stood there already
     */
    public function setAmount(Change $change, User $user, ?string $amount, ?string $reason, callable $unchanged): bool
    {
        return $this->step($change, function () use ($change, $user, $amount, $reason, $unchanged) {
            self::mustBe($change, $change->isCounting() && $user->countsChanges());
            $sums = new ChangeSums($change);
            $isTyped = $amount !== null && ($sums->unpriced() > 0 || ! ChangeSums::rows($sums->rows)->isEqualTo($amount));
            $new = $isTyped ? ['amount' => $amount, 'amount_reason' => $reason] : ['amount' => null, 'amount_reason' => null];
            if (is_written($change, $new)) {
                return false;
            }
            if ($isTyped && blank($reason)) {
                throw ValidationException::withMessages(['amount_reason' => $change->lines()->exists() ? 'Məbləğ niyə mövqelərin cəmindən fərqlidir? Səbəbini yazın.' : 'Məbləğ niyə dəyişir? Səbəbini yazın.']);
            }
            $unchanged();
            $change->forceFill($new)->save();
            journal("{$change->title()}: müqavilənin fərqi ".($isTyped ? azn($amount)." AZN yazıldı. Səbəb: {$reason}" : 'mövqelərin cəminə görə hesablanır'), $change->project);

            return true;
        });
    }

    /**
     * By how many working days the last day of the contract moves, and what becomes of the works. The customer reads the days, so they are only written while the request is counted. The works can be put right until it is decided.
     *
     * @param  ?int  $days  null leaves them and their reason as they are
     * @param  array<int, array{quantity: ?string, starts: int, ends: int}>  $works  by work in force, see ChangeDays::difference(). What follows by itself for a work that is missing here says ChangeDays::works()
     * @return bool false if all this stood there already
     */
    public function setDays(Change $change, User $user, ?int $days, ?string $reason, array $works, callable $unchanged): bool
    {
        return $this->step($change, function () use ($change, $user, $days, $reason, $works, $unchanged) {
            $new = $days === null ? [] : ['days' => $days, 'days_reason' => $days === 0 ? null : $reason];
            $isWritten = is_written($change, $new);
            self::mustBe($change, $user->editsSchedule() && ($change->isCounting() || $change->isOpen() && $isWritten));
            $tasks = ScheduleTask::present()->where('project_id', $change->project_id)->whereNotNull('quantity')->findMany(array_keys($works))->keyBy('id');
            ksort($works);
            $rows = [];
            foreach ($works as $id => $work) {
                $task = $tasks->get($id) ?? throw ValidationException::withMessages(['project' => 'Bu iş artıq qrafikdə yoxdur. Səhifəyə yenidən baxın.']);
                if ($work['quantity'] !== null && ! $task->volume('quantity')->plus($work['quantity'])->isPositive()) {
                    throw ValidationException::withMessages(["works.{$id}" => "“{$task->title}”: həcm sıfırdan böyük olmalıdır. İş qrafikdən çıxırsa, 0 yazın."]);
                }
                if ($work['quantity'] !== null && Workdays::from($task->starts_on) + $work['starts'] > Workdays::number($task->ends_on) + $work['ends']) {
                    throw ValidationException::withMessages(["works.{$id}" => "“{$task->title}”: son gün ilk gündən əvvəl ola bilməz."]);
                }
                $rows[] = new ChangeTask(['task_id' => $id, ...Arr::only($work, ['quantity', 'starts', 'ends'])]);
            }
            $same = fn (iterable $rows) => collect($rows)->map(fn (ChangeTask $row) => $row->only(['task_id', 'quantity', 'starts', 'ends']))->sortBy('task_id')->values()->all();
            if ($isWritten && $same($change->tasks()->get()) === $same($rows)) {
                return false;
            }
            if (($new['days'] ?? 0) !== 0 && blank($reason)) {
                throw ValidationException::withMessages(['days_reason' => 'Müddət niyə dəyişir? Səbəbini yazın.']);
            }
            $unchanged();
            $change->forceFill($new)->save();
            $change->tasks()->delete();
            $change->tasks()->saveMany($rows);
            journal("{$change->title()}: müddət və işlər yazıldı".($change->days === 0 ? '' : ', '.Change::inDays($change->days)), $change->project);

            return true;
        });
    }

    /**
     * What becomes of the material that is too much then. It can be put right until the request is decided.
     *
     * @param  ?callable(): void  $unchanged  refuses if a colleague has written another answer since the form was opened
     * @return bool false if it stood there already
     */
    public function setSurplus(Change $change, User $user, string $text, ?callable $unchanged = null): bool
    {
        return $this->step($change, function () use ($change, $user, $text, $unchanged) {
            self::mustBe($change, $change->isOpen() && $user->countsChanges());
            if (is_written($change, ['surplus' => $text])) {
                return false;
            }
            $unchanged && $unchanged();
            $change->forceFill(['surplus' => $text])->save();
            journal("{$change->title()}: artıq qalan material: {$text}", $change->project);

            return true;
        });
    }

    /** Whoever counts it has finished. @return bool false if that was said before */
    public function ready(Change $change, User $user): bool
    {
        return $this->step($change, function () use ($change, $user) {
            if ($change->isCounting() && $change->counted_at !== null) {
                return false;
            }
            self::mustBe($change, $change->isCounting() && $user->countsChanges());
            ($check = new ChangeCheck($change))->mustHold('countsChanges');
            $change->forceFill(['counted_at' => self::countedAt($check->sums)])->save();
            journal("{$change->title()}: hesab hazırdır", $change->project);
            // Where nobody manages the project, that is the director already.
            $this->hand($change, $change->project->inCharge(Role::Manager), "{$change->title()}: hesab hazırdır. ".($change->project->hasPerson(Role::Manager) ? 'Yoxlayın və şirkət rəhbərinə göndərin' : 'Qərarınızı gözləyir'));

            return true;
        });
    }

    /**
     * From the manager to the director.
     *
     * @param  ?string  $note  what the manager thinks of it. Neither the customer nor the foreman reads it
     * @param  (callable(ChangeCheck): void)|null  $unchanged  refuses if these are not the numbers that the manager has seen
     * @return bool false if it is there already
     */
    public function forward(Change $change, User $user, ?string $note, ?callable $unchanged = null): bool
    {
        return $this->step($change, function () use ($change, $user, $note, $unchanged) {
            if ($change->status === 'deciding') {
                return false;
            }
            self::mustBe($change, $change->isCounting() && $change->isCounted() && $user->editsProjects());
            $check = new ChangeCheck($change);
            $unchanged && $unchanged($check);
            $check->mustHold();
            // The numbers may have been put right once more since they were ready.
            $change->forceFill(['status' => 'deciding', 'counted_at' => self::countedAt($check->sums), 'note' => $note, 'return_reason' => null])->save();
            journal("{$change->title()} şirkət rəhbərinə göndərildi", $change->project);
            $this->hand($change, $change->project->inCharge(Role::Director), "{$change->title()} qərarınızı gözləyir: {$change->what}");

            return true;
        });
    }

    /** The numbers stand from now on, or since the customer has spoken about just these: then nothing was counted anew for them, see CustomerView. */
    private static function countedAt(ChangeSums $sums): Carbon
    {
        return $sums->answer()?->answered_at ?? now();
    }

    /** How the request stands and what the customer has said: whoever gives it back or ends it has to have seen that. */
    public static function stands(Change $change): string
    {
        return seen([$change->status, $change->answers->map(fn (ChangeAnswer $sheet) => [$sheet->id, $sheet->answer])->all()]);
    }

    /**
     * Back to those who count. What the customer has agreed to stays there, and holds again if the numbers come out the same.
     *
     * @param  ?callable(): void  $unchanged  refuses if it stands in another way than on the page, see stands()
     * @return bool false if it is with them already: the button was pressed twice
     */
    public function giveBack(Change $change, User $user, string $reason, ?callable $unchanged = null): bool
    {
        return $this->step($change, function () use ($change, $user, $reason, $unchanged) {
            if ($change->isCounting() && $change->counted_at === null && $change->return_reason === $reason) {
                return false;
            }
            self::mustBe($change, $user->editsProjects() && $change->isOpen() && ! ($change->isCounting() && $change->counted_at === null));
            $unchanged && $unchanged();
            $this->mustWarnIfAsked($change);
            $change->forceFill(['status' => 'counting', 'counted_at' => null, 'return_reason' => $reason])->save();
            journal("{$change->title()} yenidən hesablanır: {$reason}", $change->project);
            $this->hand($change, self::counting($change->project), "{$change->title()} yenidən hesablanmalıdır: {$reason}");

            return true;
        });
    }

    /**
     * @param  ?callable(): void  $unchanged  see giveBack()
     * @return bool false if it was taken back before: the button was pressed twice
     */
    public function withdraw(Change $change, User $user, string $reason, ?callable $unchanged = null): bool
    {
        return $this->step($change, function () use ($change, $user, $reason, $unchanged) {
            if ($change->status === 'withdrawn') {
                return false;
            }
            self::mustBe($change, $change->canBeWithdrawnBy($user));
            $unchanged && $unchanged();
            $this->end($change, $user, 'withdrawn', $reason);

            return true;
        });
    }

    /**
     * The director says no.
     *
     * @param  ?callable(): void  $unchanged  see giveBack()
     * @return bool false if that was said before
     */
    public function refuse(Change $change, User $user, string $reason, ?callable $unchanged = null): bool
    {
        return $this->step($change, function () use ($change, $user, $reason, $unchanged) {
            if ($change->status === 'refused') {
                return false;
            }
            self::mustBe($change, $user->isDirector() && in_array($change->status, ['counting', 'deciding'], true));
            $unchanged && $unchanged();
            $this->end($change, $user, 'refused', $reason);

            return true;
        });
    }

    /** @return array<string, mixed> what the customer reads, kept as it is now, see ChangeAnswer */
    private static function sheet(ChangeSums $sums): array
    {
        $change = $sums->change;

        return ['what' => $change->what, 'lines' => $sums->sheet(), 'amount' => (string) $sums->amount(), 'vat' => $change->project->contract->vat, 'amount_reason' => $change->amount_reason, 'days' => $change->days, 'days_reason' => $change->days_reason];
    }

    /** The sheet as it would be sent now, to be looked at before that or to be signed on paper. Nothing is written. */
    public static function preview(ChangeSums $sums): ChangeAnswer
    {
        return (new ChangeAnswer(self::sheet($sums)))->setRelation('change', $sums->change);
    }

    /** What an answer of today would be about: the sheet that the customer has got, or the numbers as they would be sent. */
    public static function current(ChangeSums $sums): ChangeAnswer
    {
        return $sums->change->status === 'asked' ? $sums->change->lastSheet() : self::preview($sums);
    }

    /**
     * The customer gets it: the rows, the sum and the days as they are now. Until the answer is here nothing of it changes, unless somebody takes it back.
     *
     * @param  string  $answerBy  the day until which an answer is waited for
     * @param  array<int>  $files  photos and papers of the request that the customer may open. What was opened before stays open
     * @param  callable(ChangeCheck): void  $unchanged  refuses if these are not the numbers that the director has seen
     */
    public function send(Change $change, User $user, string $answerBy, array $files, string $formKey, callable $unchanged): ChangeAnswer
    {
        return $this->step($change, function () use ($change, $user, $answerBy, $files, $formKey, $unchanged) {
            if ($known = $change->answers()->firstWhere('form_key', $formKey)) {
                return $known;
            }
            self::mustBe($change, $user->isDirector() && in_array($change->status, ['counting', 'deciding'], true));
            $check = new ChangeCheck($change);
            $unchanged($check);
            $check->mustHold();
            if ($check->sums->isAgreed()) {
                throw ValidationException::withMessages(['project' => $check->sums->needsConsent() ? self::AGREED : self::UNASKED]);
            }
            $change->attachments()->whereKey($files)->update(['visible_to_customer' => true]);
            $shown = $change->attachments()->where('visible_to_customer', true)->pluck('id')->all();
            $sheet = $change->answers()->make([...self::sheet($check->sums), 'files' => $shown, 'answer_by' => $answerBy, 'form_key' => $formKey]);
            $sheet->forceFill(['sent_by' => $user->id, 'sent_at' => now()])->save();
            $change->forceFill(['status' => 'asked', 'counted_at' => $change->counted_at ?? now(), 'return_reason' => null])->save();
            Notices::settle($change->subject(), 'change');
            journal("{$change->title()} sifarişçiyə göndərildi. Cavab {$sheet->answer_by->format('d.m.Y')} tarixinə qədər gözlənilir", $change->project);
            Project::mustWarn();

            return $sheet;
        });
    }

    /** The first time that somebody of the customer opens it. The manager, who may have to ask by phone, is reminded in other words from then on. */
    public function seen(ChangeAnswer $sheet, User $user): void
    {
        if ($user->isOutsider() && $sheet->isWaiting() && $sheet->seen_at === null && ! $sheet->change->project->isClosed()) {
            $sheet->change->project->exclusively(fn () => ChangeAnswer::whereKey($sheet->id)->whereNull('seen_at')->whereNull('answer')->update(['seen_by' => $user->id, 'seen_at' => now()]));
        }
        Notices::seen($user, $sheet->subject());
    }

    /**
     * What a representative says in the cabinet, about just this sheet. The first answer counts.
     *
     * @param  string  $answer  see ChangeAnswer::ANSWERS
     * @return bool false if this very person has said the same already
     */
    public function answer(ChangeAnswer $sheet, User $user, string $answer, ?string $comment): bool
    {
        return $this->step($change = $sheet->change, function () use ($change, $sheet, $user, $answer, $comment) {
            $sheet = $change->answers()->findOrFail($sheet->id)->setRelation('change', $change);
            if ($sheet->answer !== null) {
                if (! $sheet->isOnPaper() && $sheet->only(['user_id', 'answer', 'comment']) === ['user_id' => $user->id, 'answer' => $answer, 'comment' => $comment]) {
                    return false;
                }
                throw ValidationException::withMessages(['project' => "Artıq cavab verilib: {$sheet->answeredText()}. Səhvdirsə, şirkətə xəbər verin."]);
            }
            if ($change->status !== 'asked' || $change->lastSheet()->isNot($sheet)) {
                throw ValidationException::withMessages(['project' => match (true) {
                    $change->status === 'asked' => 'Bu, köhnə vərəqdir: sonra yenisi göndərilib. Yeni vərəqi oxuyun və ona cavab verin.',
                    $change->isOpen() => 'Bu sorğu yenidən hesablanır. Yeni vərəq göndərildikdə cavab verə bilərsiniz.',
                    default => 'Bu sorğu bağlanıb, cavab lazım deyil.',
                }]);
            }
            // The right may have been taken away while the page was open.
            if (! $user->mayAgree($change->project)) {
                throw ValidationException::withMessages(['project' => 'Bu layihədə müqavilə dəyişikliklərinə cavab vermək hüququnuz yoxdur.']);
            }
            if ($answer === 'no' && blank($comment)) {
                throw ValidationException::withMessages(['comment' => 'Niyə razı deyilsiniz? Yazın.']);
            }
            $this->write($change, $sheet, $user, ['answer' => $answer, 'comment' => $comment]);

            return true;
        });
    }

    /**
     * What the customer has said on paper, in a letter or in a messenger, whether anything was sent here or not. Once the request is in force it is the signed sheet that has come after all.
     *
     * @param  array{answer: string, name: string, dated_on: string, comment: ?string, form_key: string}  $said  whose answer it is, and of which day
     * @param  list<UploadedFile>  $files  the paper itself
     * @param  (callable(ChangeAnswer): void)|null  $unchanged  refuses if this is not the sheet that stood on the page
     * @return bool false if it is written down already
     */
    public function paper(Change $change, User $user, array $said, array $files, ?callable $unchanged = null): bool
    {
        return $this->step($change, function () use ($change, $user, $said, $files, $unchanged) {
            [$sums, $known, $isInForce] = [new ChangeSums($change), $change->answers->firstWhere('form_key', $said['form_key']), $change->status === 'approved'];
            self::mustBe($change, $user->editsProjects() && ($isInForce || $change->isOpen()));
            $keep = fn (ChangeAnswer $sheet) => count(array_filter($files, fn (UploadedFile $file) => Attachment::keep($file, $sheet->setRelation('change', $change), $user)));
            foreach (array_filter([$known, $change->lastAnswer()]) as $sheet) {
                if ($sheet->isOnPaper() && [$sheet->answer, $sheet->name, $sheet->dated_on->format('Y-m-d'), $sheet->comment] === [$said['answer'], $said['name'], $said['dated_on'], $said['comment']] && ($isInForce ? $sheet->in_force : $sums->isSame($sheet))) {
                    // The same answer once more may bring another page of it.
                    return $keep($sheet) > 0;
                }
            }
            self::mustBe($change, $sums->needsConsent() && ! $sums->isUnknown() && ($isInForce ? $said['answer'] === 'yes' : $change->isCounted()));
            if (! $files) {
                throw ValidationException::withMessages(['files' => self::PAPERLESS]);
            }
            // What was sent is what was signed, and what is in force was agreed to as it stood in the sheet by which it came into force.
            // Whoever goes back in the browser to put a slip of the pen right sends another answer with the same form.
            $sheet = $change->status === 'asked' ? $change->lastSheet()
                : $change->answers()->make([...$isInForce ? $sums->answer()->only(['what', 'lines', 'amount', 'vat', 'amount_reason', 'days', 'days_reason']) : self::sheet($sums), 'form_key' => $known ? (string) Str::uuid() : $said['form_key']]);
            if ($unchanged && ! $isInForce) {
                $unchanged($sheet);
            }
            $this->write($change, $sheet, $user, [...Arr::only($said, ['answer', 'comment', 'name', 'dated_on']), 'in_force' => $isInForce]);
            $keep($sheet);

            return true;
        });
    }

    /** A paper that was put there by mistake goes away, for the customer too. An answer on paper always has one: the right one has to be there before. */
    public function dropPaper(Change $change, User $user, int $id, string $reason): void
    {
        $this->step($change, function () use ($change, $user, $id, $reason) {
            self::mustBe($change, $user->editsProjects());
            [$sheets, $holds] = [$change->answers->load('attachments'), (new ChangeSums($change))->answer()];
            if (! $sheet = $sheets->first(fn (ChangeAnswer $one) => $one->attachments->contains($id))) {
                return;
            }
            $alike = $sheets->filter(fn (ChangeAnswer $one) => $one->answer === $sheet->answer && $one->isLike($sheet));
            $isLast = $alike->flatMap->attachments->count() === 1;
            if ($isLast && $holds?->isOnPaper() && $alike->contains($holds)) {
                throw ValidationException::withMessages(['reason' => 'Sifarişçinin cavabı yalnız bu sənədlə təsdiqlənir. Əvvəlcə düzgün sənədi əlavə edin, sonra bunu silin.']);
            }
            $file = $sheet->attachments->find($id);
            $file->delete();
            // The request says something else by now, and no paper can be put there any more. If it ever comes back to these numbers, the customer has to be asked: an answer without a paper is none.
            $bare = $isLast ? $alike->filter->isOnPaper() : $alike->take(0);
            foreach ($bare as $one) {
                $one->sent_at ? $one->forceFill(array_fill_keys(['answer', 'comment', 'user_id', 'answered_at', 'name', 'dated_on'], null))->save() : $one->delete();
            }
            journal("{$change->title()}: cavabın sənədi silindi: {$file->original_name}. Səbəb: {$reason}".($bare->isEmpty() ? '' : '. Bu cavab artıq sayılmır'), $change->project);
        });
    }

    /** The answer is in the system now. It changes nothing by itself: the director decides, and has it before his eyes. */
    private function write(Change $change, ChangeAnswer $sheet, User $user, array $said): void
    {
        $sheet->forceFill([...$said, 'user_id' => $user->id, 'answered_at' => now()])->save();
        $sheet->load('user');
        $text = "{$change->title()}: ".($sheet->answer === 'yes' ? 'sifarişçi razıdır' : 'sifarişçi razı deyil');
        journal("{$text} ({$sheet->answeredText()})".($sheet->comment ? ". {$sheet->comment}" : ''), $change->project);
        if ($isAsked = $change->status === 'asked') {
            Project::mustWarn();
        }
        // It is about the numbers as they stand now, see countedAt().
        if ($change->isOpen() && $change->counted_at !== null) {
            $change->forceFill(['status' => $isAsked ? 'deciding' : $change->status, 'counted_at' => $sheet->answered_at])->save();
        }
        // As long as it is counted, the paper lies there for the director to come.
        if ($change->status === 'deciding') {
            $this->hand($change, [...$change->project->inCharge(Role::Director), ...$change->project->inCharge(Role::Manager)], "{$text}. Qərar şirkət rəhbərindədir");
        }
    }

    /**
     * It comes into force: all of it in one operation, or nothing, see Enactment. It can never be taken back, only changed by another request.
     *
     * @param  callable(ChangeCheck): void  $unchanged  refuses if these are not the numbers that the director has seen
     * @return bool false if it is in force already: the button was pressed twice, or a colleague was quicker
     */
    public function approve(Change $change, User $user, callable $unchanged): bool
    {
        return $this->step($change, function () use ($change, $user, $unchanged) {
            if ($change->status === 'approved') {
                return false;
            }
            $check = new ChangeCheck($change);
            if ($change->status === 'asked' || $change->isOpen() && ! $check->sums->isAgreed()) {
                throw ValidationException::withMessages(['project' => self::UNANSWERED]);
            }
            self::mustBe($change, $user->isDirector() && $change->isOpen());
            $unchanged($check);
            $check->mustHold();
            $check->sums->needsConsent() && $check->sums->answer()->forceFill(['in_force' => true])->save();
            (new Enactment($check, $user, $this->planning))->run();

            return true;
        });
    }

    /** It is over, and nothing has changed by it. */
    private function end(Change $change, User $user, string $status, string $reason): void
    {
        $this->mustWarnIfAsked($change);
        $change->forceFill(['status' => $status, 'decided_by' => $user->id, 'decided_at' => now(), 'decide_reason' => $reason])->save();
        $said = "{$change->title()}: ".Change::STATUSES[$status].". Səbəb: {$reason}";
        journal($said, $change->project);
        Notices::settle($change->subject(), 'change');
        Notices::tell('change_result', $change->subject(), $change->project, self::everybody($change->project, [$change->user]), $said);
    }

    /** The representatives of the customer are reminded of what they were sent only as long as an answer is waited for. */
    private function mustWarnIfAsked(Change $change): void
    {
        if ($change->status === 'asked') {
            Project::mustWarn();
        }
    }

    /**
     * In a closed project nobody can decide on anything. Called where it is closed, after everything else there has been told to rest.
     */
    public static function close(Project $project): void
    {
        $open = Change::open()->with('user')->where('project_id', $project->id)->get();
        if ($open->isEmpty()) {
            return;
        }
        $reason = 'Layihə bağlanıb';
        Change::whereKey($open->modelKeys())->update(['status' => 'withdrawn', 'decided_by' => auth()->id(), 'decided_at' => now(), 'decide_reason' => $reason]);
        $said = fn (Change $change) => "{$change->title()}: ".Change::STATUSES['withdrawn'].". Səbəb: {$reason}";
        journal($open->map($said)->implode('; '), $project);
        Notices::tellOf('change_result', $open->mapWithKeys(fn (Change $change) => [$change->subject() => $said($change)])->all(), $project, self::everybody($project, $open->pluck('user')));
    }

    /**
     * Whose turn it is now is told of it, and nobody waits for the step before any more. No sums: the foreman is told as well.
     *
     * @param  iterable<User>  $people
     */
    private function hand(Change $change, iterable $people, string $text): void
    {
        Notices::settle($change->subject(), 'change');
        // The words are for these people. The others keep what they were told when it was their turn.
        Notices::tellOf('change', [$change->subject() => $text], $change->project, $people);
    }

    /** @return list<User> whoever counts it, and the manager, who answers for the project. No director stands in for an estimator: such a team has one step less */
    private static function counting(Project $project): array
    {
        return [...$project->hasPerson(Role::Estimator) ? $project->inCharge(Role::Estimator) : [], ...$project->inCharge(Role::Manager)];
    }

    /**
     * Those whose work it is about.
     *
     * @param  iterable<User>  $authors
     * @return list<User>
     */
    public static function everybody(Project $project, iterable $authors): array
    {
        return [...$authors, ...$project->inCharge(Role::Manager), ...$project->loadMissing('members.roles')->members->filter(fn (User $person) => $person->is_active && $person->hasRole(Role::Estimator, Role::Foreman))];
    }
}
