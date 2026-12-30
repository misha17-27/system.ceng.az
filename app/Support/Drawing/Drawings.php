<?php

namespace App\Support\Drawing;

use App\Models\Attachment;
use App\Models\Difference;
use App\Models\Drawing;
use App\Models\DrawingLine;
use App\Models\DrawingTable;
use App\Models\EstimateLine;
use App\Models\Project;
use App\Models\User;
use App\Rules\Amount;
use App\Support\Estimate\Estimates;
use App\Support\Notices;
use App\Support\Supply\Items;
use App\Support\Text;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

/** The drawings of a project, what the engineer has written down from them, and what was decided about the differences. The estimate never changes here. */
class Drawings
{
    /** What goes over to the next version of a document. */
    private const COPIED = ['position', 'site_id', 'place', 'name', 'unit', 'quantity', 'estimate_line_id', 'is_part', 'is_apart', 'is_found', 'refused', 'per', 'factor', 'factor_unit', 'user_id', 'written_at'];

    /** How many volumes of a table the journal names. */
    private const NAMED = 20;

    /**
     * New documents, one for every file. Pressing the button twice keeps them once.
     *
     * @param  array<UploadedFile>  $files
     * @param  array{kind: string, dated_on: ?string, form_key: string}  $data
     * @return Collection<int, Drawing>
     */
    public function add(Project $project, array $files, User $user, array $data): Collection
    {
        return Estimates::open($project, function () use ($project, $files, $user, $data) {
            $files = collect($files)->values()->keyBy(fn (UploadedFile $file, int $index) => Uuid::uuid5($data['form_key'], (string) $index)->toString());
            $known = Drawing::whereIn('form_key', $files->keys())->get()->toBase();
            $names = self::names($project);
            // All names are looked at before the first file is stored.
            foreach ($new = $files->except($known->pluck('form_key')) as $file) {
                if (in_array(Text::plain($name = self::nameOf($file)), $names, true)) {
                    throw ValidationException::withMessages(['files' => "“{$name}” adlı sənəd artıq var. Bu, onun yeni versiyasıdırsa, həmin sənədi açın və “Yeni versiya” düyməsini basın. Başqa sənəddirsə, faylın adını dəyişin."]);
                }
                $names[] = Text::plain($name);
            }

            return $known->concat($new->map(fn (UploadedFile $file, string $key) => $this->keep($project, $file, $user, [...$data, 'form_key' => $key, 'name' => self::nameOf($file)]))->values());
        });
    }

    /** @return array<string> what the documents are called, except this one */
    private static function names(Project $project, ?Drawing $except = null): array
    {
        return Drawing::present($project)->reject(fn (Drawing $drawing) => $drawing->is($except))->map(fn (Drawing $drawing) => Text::plain($drawing->name))->all();
    }

    /** "AR-12 Dam planı.pdf" becomes "AR-12 Dam planı". */
    private static function nameOf(UploadedFile $file): string
    {
        return mb_substr(Text::clean(str_replace('_', ' ', pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME))), 0, 200) ?: 'Adsız sənəd';
    }

    private function keep(Project $project, UploadedFile $file, User $user, array $data): Drawing
    {
        $drawing = Drawing::create([...$data, 'project_id' => $project->id, 'user_id' => $user->id]);
        Attachment::keep($file, $drawing, $user);
        journal("{$drawing->title()} yükləndi", $project);

        return $drawing;
    }

    /**
     * The next version of a document. It begins with what was written down from the former one: only what has changed is left to correct.
     *
     * @param  array{dated_on: ?string, note: ?string, form_key: string}  $data
     */
    public function renew(Drawing $last, UploadedFile $file, User $user, array $data): Drawing
    {
        return Estimates::open($last->project, function () use ($last, $file, $user, $data) {
            if ($known = Drawing::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            self::mustBePresent($last);
            $drawing = $this->keep($last->project, $file, $user, [...$data, ...$last->only(['kind', 'name']), 'first_id' => $last->document(), 'version' => $last->version + 1]);
            DB::table('drawing_lines')->insertUsing(['drawing_id', 'first_id', ...self::COPIED], DB::table('drawing_lines')->where('drawing_id', $last->id)->orderBy('position')->orderBy('id')
                ->selectRaw('cast(? as bigint), coalesce(first_id, id)', [$drawing->id])->addSelect(self::COPIED));

            return $drawing;
        });
    }

    private static function mustBePresent(Drawing $drawing): void
    {
        if (! $drawing->refresh()->isPresent()) {
            throw ValidationException::withMessages(['project' => 'Bu sənədin daha yeni versiyası var. Dəyişikliyi orada edin.']);
        }
    }

    /** What was read from a former version stays as it was. */
    private function change(Drawing $drawing, callable $work): mixed
    {
        return Estimates::open($drawing->project, function () use ($drawing, $work) {
            self::mustBePresent($drawing);
            $result = $work();
            self::settle($drawing->project);

            return $result;
        });
    }

    /**
     * The name, the kind and the day of a document.
     *
     * @param  callable  $unchanged  refuses if someone else has saved them in the meantime
     */
    public function describe(Drawing $drawing, array $data, callable $unchanged): void
    {
        $this->change($drawing, function () use ($drawing, $data, $unchanged) {
            $unchanged();
            if (in_array(Text::plain($data['name']), self::names($drawing->project, except: $drawing), true)) {
                throw ValidationException::withMessages(['name' => "“{$data['name']}” adlı başqa sənəd artıq var. Başqa ad yazın."]);
            }
            $before = $drawing->title();
            $drawing->fill($data);
            if ($drawing->isDirty()) {
                $drawing->save();
                // All versions of a document have one name.
                Drawing::whereKey($drawing->versions()->modelKeys())->update($drawing->only(['name', 'kind']));
                journal("{$before}: ad, növ və ya tarix düzəldildi. İndi: {$drawing->title()}", $drawing->project);
            }
        });
    }

    /** Everything that is in the document has been written down, or that was said too early. */
    public function read(Drawing $drawing, User $user, bool $done): void
    {
        $this->change($drawing, function () use ($drawing, $user, $done) {
            if ($drawing->isChecked() !== $done) {
                $drawing->forceFill(['checked_by' => $done ? $user->id : null, 'checked_at' => $done ? now() : null])->save();
                journal("{$drawing->title()}: ".($done ? 'tam yoxlanıldı' : 'yoxlama davam edir'), $drawing->project);
            }
        });
    }

    /**
     * The last version goes away with everything that was written down from it, and the former one counts again.
     *
     * @param  callable  $unchanged  refuses if someone has written something into it that the person has not seen
     */
    public function drop(Drawing $drawing, callable $unchanged): void
    {
        $this->change($drawing, function () use ($drawing, $unchanged) {
            $unchanged();
            [$files, $lines] = [$drawing->attachments, $drawing->lines()->count()];
            $drawing->delete();
            // The estimate may have changed since the former version was the last one, and what a unit makes there may have been corrected.
            self::follow($drawing->project, Drawing::present($drawing->project)->first(fn (Drawing $last) => $last->document() === $drawing->document())?->id);
            journal("{$drawing->title()} silindi".($lines ? ", {$lines} həcm ilə birlikdə" : ''), $drawing->project);
            // A file does not come back, so it goes last.
            $files->each->delete();
        });
    }

    /**
     * Something that the engineer has read from a document. If it is not said which line of the estimate it is, one with the same name is looked for.
     *
     * @param  array{site_id: int, name: string, unit: string, quantity: ?string, place: ?string, estimate_line_id: ?int, form_key: string}  $data
     */
    public function write(Drawing $drawing, array $data, User $user): DrawingLine
    {
        return $this->change($drawing, function () use ($drawing, $data, $user) {
            if ($known = DrawingLine::firstWhere('form_key', $data['form_key'])) {
                return $known;
            }
            $line = (new DrawingLine([...$data, 'drawing_id' => $drawing->id, 'is_apart' => $drawing->isVisit(), 'user_id' => $user->id, 'written_at' => now(), 'position' => 1 + (int) $drawing->lines()->reorder()->max('position')]))->setRelation('drawing', $drawing);
            self::recognize($drawing->project, [$line]);
            $line->save();
            journal("{$drawing->title()}: {$line->name}, {$line->said()} yazıldı", $drawing->project);

            return $line;
        });
    }

    /** @param callable $unchanged refuses if someone else has saved this line in the meantime */
    public function correct(DrawingLine $line, array $data, User $user, callable $unchanged): void
    {
        $this->change($line->drawing, function () use ($line, $data, $user, $unchanged) {
            $line->refresh();
            $unchanged();
            $before = "{$line->name}, {$line->said()}";
            $line->fill($data);
            if ($line->isDirty()) {
                self::rename($line);
                self::recognize($line->drawing->project, [$line]);
                $line->fill(['user_id' => $user->id, 'written_at' => now()])->save();
                journal("{$line->drawing->title()}: {$before} → {$line->name}, {$line->said()}", $line->drawing->project);
            }
        });
    }

    /** @param callable $unchanged refuses if somebody has corrected it or decided about it since the person has seen it */
    public function erase(DrawingLine $line, callable $unchanged): void
    {
        $this->change($line->drawing, function () use ($line, $unchanged) {
            $line->refresh();
            $unchanged();
            $line->delete();
            if ($line->drawing->isVisit()) {
                self::forget($line->drawing->project, [$line->root()]);
            }
            journal("{$line->drawing->title()}: {$line->name}, {$line->said()} silindi", $line->drawing->project);
        });
    }

    /**
     * What was found on the site is taken back. Nothing else in the project is about it, so what was decided about it goes as well.
     *
     * @param  array<int>  $roots
     */
    public static function forget(Project $project, array $roots): void
    {
        Difference::about($project->id, $roots)->each->delete();
        self::settle($project);
    }

    /**
     * Lines of the estimate that are called the same as something that it does not seem to have, perhaps with another mark: the engineer decides whether one of them is it.
     *
     * @return Collection<int, EstimateLine> those in the same building first
     */
    public static function namesakes(Project $project, Gap $gap): Collection
    {
        $names = $gap->sources->map(fn (DrawingLine $line) => Text::plain($line->name))->unique();
        $isLike = fn (string $name, EstimateLine $line) => $name === Text::plain($line->name) || filled($line->spec) && str_starts_with($name, Text::plain($line->name).' ');

        return Items::works($project, $project->sites->modelKeys())->get()->toBase()->filter(fn (EstimateLine $line) => $names->contains(fn (string $name) => $isLike($name, $line)))
            ->sortBy(fn (EstimateLine $line) => $line->site_id !== $gap->site()->id)->take(5)->values();
    }

    /** It is called otherwise now, or stands in another building: whatever was known of its former name was about something else. What somebody has found in the estimate stays there. */
    private static function rename(DrawingLine $line): void
    {
        if (! $line->isDirty('estimate_line_id') && ($line->is_found || $line->planned() === null) && Text::key($line->site_id, $line->name) !== Text::key($line->getOriginal('site_id'), $line->getOriginal('name'))) {
            $line->fill([...DrawingLine::FREE, 'is_apart' => $line->drawing->isVisit()]);
        }
    }

    private const PLAN = ['id', 'site_id', 'name', 'unit', 'spec', 'removed_in', 'removed_after'];

    /**
     * What the estimate has now in these buildings.
     *
     * @param  array<int>  $sites
     * @param  array<int, int>  $mains  lines for which another one stands, see DrawingCheck::kin(). They are called the same, and nobody has to say which of them is meant
     * @return array<string, list<object>> by whatever each line is called, see EstimateLine::calls()
     */
    private static function named(Project $project, array $sites, array $mains = []): array
    {
        $names = [];
        foreach (Items::works($project, array_values(array_unique($sites)))->toBase()->get(self::PLAN) as $plan) {
            foreach (isset($mains[$plan->id]) ? [] : EstimateLine::calls($plan) as $name) {
                $names[$name][] = $plan;
            }
        }

        return $names;
    }

    /**
     * The only one of these lines that a volume can speak of. If they have one name and one mark, it is the one in the same unit; otherwise the engineer has to say which it is.
     *
     * @param  array<object>  $plans
     */
    private static function only(array $plans, DrawingLine $line): ?object
    {
        if (count($plans) > 1 && count(array_unique(array_map(EstimateLine::full(...), $plans))) === 1) {
            $plans = array_filter($plans, fn (object $plan) => $line->isIn($plan->unit));
        }

        return count($plans) === 1 ? reset($plans) : null;
    }

    /**
     * Finds the line of the estimate that a volume speaks of: the one with its name in its building. Until somebody has said which line it is, this is looked up anew every time.
     * Where somebody has said that it is another one, nothing is looked for. What one unit makes may have been confirmed for that line already, and then it is not asked once more.
     * Work that was found on the site is more than the estimate has, whatever it is called.
     *
     * @param  array<DrawingLine>  $lines  not saved yet
     */
    private static function recognize(Project $project, array $lines): void
    {
        $mains = DrawingCheck::kin($project)[1];
        foreach ($mains ? $lines : [] as $line) {
            $line->estimate_line_id = $mains[$line->estimate_line_id ?? 0] ?? $line->estimate_line_id;
        }
        $plans = EstimateLine::whereIntegerInRaw('id', array_filter(array_unique(array_map(fn (DrawingLine $line) => (int) $line->estimate_line_id, $lines))))->toBase()->get(self::PLAN)->keyBy('id');
        $isPlanned = fn (DrawingLine $line) => isset($plans[$line->estimate_line_id ?? 0]) && $plans[$line->estimate_line_id]->removed_in === null;
        $here = Drawing::present($project)->modelKeys();
        if ($open = array_filter($lines, fn (DrawingLine $line) => ! $line->is_apart && ($line->is_found || ! $isPlanned($line)))) {
            $names = self::named($project, [...array_map(fn (DrawingLine $line) => $line->site_id, $open), ...$plans->pluck('site_id')->all()], $mains);
            // Somebody has said of a volume with this name that it is not that line. A new one is not taken for it either.
            $said = DrawingLine::whereIntegerInRaw('drawing_id', $here)->where(fn (Builder $query) => $query->where('is_apart', true)->orWhere('is_part', true)->orWhereNotNull('refused'))
                ->get(['site_id', 'name', 'is_part', 'is_apart', 'refused'])->groupBy(fn (DrawingLine $line) => Text::key($line->site_id, $line->name));
            foreach ($open as $line) {
                $name = Text::key($line->site_id, $line->name);
                $was = $plans[$line->estimate_line_id ?? 0] ?? null;
                // The estimate has lost the line that somebody has found for it, and may have it again under another number. What stood there next to it all the time is not it, whatever it is called.
                $isLost = $was?->removed_in !== null && ! $line->is_found;
                $found = self::only($isLost
                    ? array_filter($names[EstimateLine::full($was)] ?? [], fn (object $plan) => $plan->id > ($was->removed_after ?? PHP_INT_MAX) && EstimateLine::full($plan) === EstimateLine::full($was))
                    : $names[$name] ?? [], $line);
                if ($was === null && ! $line->exists && $same = $said[$name] ?? null) {
                    $line->refuse(...$same->pluck('refused')->flatten()->filter());
                    $line->is_apart = $same->contains(fn (DrawingLine $other) => $other->is_part || $other->is_apart && ! $other->refused);
                }
                if ($found && ($line->is_apart || $line->isRefused($found))) {
                    $found = null;
                }
                if ($found) {
                    $plans[$found->id] = $found;
                }
                $line->fill(match (true) {
                    $isLost => $found ? ['estimate_line_id' => $found->id] : ['name' => self::nameAlone($line, $was)],
                    // What was confirmed for one line says nothing about another.
                    $found !== null => [...$was && $was->id !== $found->id ? DrawingLine::FREE : [], 'estimate_line_id' => $found->id, 'is_part' => false, 'is_found' => true],
                    $was === null => ['estimate_line_id' => null, 'is_part' => false, 'is_found' => false],
                    // Now there are several, or that one stands in another building. If only its name has been corrected, it is still the same line.
                    isset($names[$name]) || $was->site_id !== $line->site_id => DrawingLine::FREE,
                    default => [],
                });
            }
        }
        $linked = collect($lines)->filter(fn (DrawingLine $line) => $isPlanned($line) && ! $line->is_part);
        $others = DrawingLine::whereIntegerInRaw('drawing_id', $here)->whereNotNull('factor')->whereIntegerNotInRaw('id', collect($lines)->map(fn (DrawingLine $line) => $line->id)->filter()->all())
            ->whereIntegerInRaw('estimate_line_id', $linked->map(fn (DrawingLine $line) => $line->estimate_line_id)->unique()->all())->orderBy('id')->get();
        $of = fn (DrawingLine $line) => $line->estimate_line_id.'|'.Text::plain($line->unit);
        // What was confirmed for these volumes was about the units that they had then. There is one answer for all volumes of a line, and the others may have a newer one: the last one counts.
        $known = $linked->filter(fn (DrawingLine $line) => Text::plain($line->getOriginal('unit')) === Text::plain($line->unit))->concat($others)
            ->filter(fn (DrawingLine $line) => $line->factor !== null && $line->factorTo($plans[$line->estimate_line_id]->unit) !== null)->keyBy($of);
        foreach ($linked as $line) {
            $same = $line->isIn($plans[$line->estimate_line_id]->unit) ? null : $known[$of($line)] ?? null;
            $line->fill(['per' => $same?->per, 'factor' => $same?->factor, 'factor_unit' => $same?->factor_unit]);
        }
    }

    /**
     * What a volume is called when the line that somebody has found for it is gone. With its name alone it could be any pipe, so it takes the mark along.
     * What the system has found by the name alone never had one.
     */
    private static function nameAlone(DrawingLine $line, object $was): string
    {
        return $line->is_found || $line->is_part || Text::plain($line->name) !== Text::plain($was->name) ? $line->name : EstimateLine::marked($line->name, $was->spec);
    }

    /**
     * The estimate has changed: what it did not have may stand there by now, and what was asked may be answered. Called at the end of the same transaction, see Estimates.
     *
     * @param  ?int  $returned  a version of a document that counts again: what a unit makes may have been corrected since
     */
    public static function follow(Project $project, ?int $returned = null): void
    {
        if ($project->drawings()->doesntExist()) {
            return;
        }
        $lines = DrawingLine::with('estimateLine')->whereIntegerInRaw('drawing_id', Drawing::present($project)->modelKeys())->where('is_apart', false)->get()
            ->filter(fn (DrawingLine $line) => $line->is_found || $line->planned() === null || $line->drawing_id === $returned);
        self::recognize($project, $lines->all());
        [$found, $lost] = $lines->filter(fn (DrawingLine $line) => $line->isDirty('estimate_line_id'))->partition(fn (DrawingLine $line) => $line->estimate_line_id !== null);
        if ($found->isNotEmpty()) {
            journal("Cizgilərdəki {$found->count()} həcm smetada eyni adlı mövqe ilə tutuşduruldu", $project);
        }
        if ($lost->isNotEmpty()) {
            journal("Cizgilərdəki {$lost->count()} həcmin smetadakı mövqeyi artıq dəqiq deyil: yenidən göstərilməlidir", $project);
        }
        rewrite('drawing_lines', $lines->filter(fn (DrawingLine $line) => $line->isDirty())->map(fn (DrawingLine $line) => $line->getAttributes())->values()->all());
        self::settle($project);
    }

    /**
     * Lines of the estimate are about to be deleted, and with them goes what was known about them. A line that stays under the same name may be another pipe:
     * nobody has said that the drawing means that one.
     *
     * @param  array<int>  $ids
     */
    public static function release(Project $project, array $ids): void
    {
        $held = DrawingLine::whereIntegerInRaw('estimate_line_id', $ids)->where('is_part', false);
        // These are looked up by their names again.
        $held->clone()->where('is_found', true)->update(DrawingLine::FREE);
        $lines = $held->with('estimateLine')->get();
        $names = self::named($project, $lines->pluck('site_id')->all());
        foreach ($lines as $line) {
            $line->name = self::nameAlone($line, $line->estimateLine);
            $left = array_filter($names[Text::key($line->site_id, $line->name)] ?? [], fn (object $plan) => ! in_array($plan->id, $ids, true));
            $line->refuse(...array_values(array_map(EstimateLine::thing(...), $left)));
        }
        rewrite('drawing_lines', $lines->filter(fn (DrawingLine $line) => $line->isDirty())->map(fn (DrawingLine $line) => $line->getAttributes())->values()->all());
    }

    /** A question that has found its answer waits for nobody any more, and one that is still open is told with the present numbers. */
    private static function settle(Project $project): void
    {
        // What the company provides because of the drawings is a part of what is needed.
        Notices::surplus($project);
        $told = Notices::waitingFor('difference', $project);
        if (! $told) {
            return;
        }
        $open = (new DrawingCheck($project))->open()->filter(fn (Gap $gap) => $gap->last()?->decision === Difference::OPEN)->keyBy(fn (Gap $gap) => $gap->last()->subject());
        foreach ($told as $subject) {
            isset($open[$subject]) ? Notices::resume('difference', $subject, $open[$subject]->notice()) : Notices::pause('difference', $subject);
        }
    }

    /**
     * What was filled in a table: see DrawingSheet for how it is read, and DrawingMerge for what it makes of the document.
     *
     * @param  array{rows: list<DrawnRow>, problems: list<array>, taken: ?int, by: ?int, tokens: list<string>, made: list<int>}  $table
     * @param  bool  $only  what the table does not have is deleted
     * @param  callable  $unchanged  refuses if the document has changed since the person has opened the page
     * @return DrawingMerge if it has problems, nothing was saved
     */
    public function load(Drawing $drawing, array $table, bool $only, User $user, callable $unchanged): DrawingMerge
    {
        return $this->change($drawing, function () use ($drawing, $table, $only, $user, $unchanged) {
            self::recognize($drawing->project, array_map(fn (DrawnRow $row) => $row->line, $table['rows']));
            $merge = new DrawingMerge($drawing, $table, $only, $user);
            if ($merge->problems) {
                return $merge;
            }
            if ($only) {
                $unchanged();
                $merge->dropRest();
            }
            $by = ['user_id' => $user->id, 'written_at' => now()];
            array_map(self::rename(...), $merge->changed);
            self::recognize($drawing->project, $merge->changed);
            rewrite('drawing_lines', array_map(fn (DrawingLine $line) => $line->fill($by)->getAttributes(), array_values($merge->changed)));
            $position = $last = (int) $drawing->lines()->reorder()->max('position');
            foreach (array_chunk($merge->new, 200) as $chunk) {
                $rows = [];
                foreach ($chunk as $line) {
                    $rows[] = [...array_fill_keys(self::COPIED, null), ...$line->fill([...$by, 'drawing_id' => $drawing->id, 'position' => ++$position])->getAttributes()];
                }
                DrawingLine::insert($rows);
            }
            $numbers = $drawing->lines()->where('position', '>', $last)->pluck('id');
            foreach ($merge->new as $index => $line) {
                $line->id = $numbers[$index];
            }
            DrawingLine::whereKey($merge->gone->map(fn (DrawingLine $line) => $line->id)->all())->delete();
            DrawingTable::keep($drawing, $table['tokens'][0] ?? '', $user, $merge->memories());
            if (! $merge->isEmpty()) {
                $list = fn (string $title, array $texts) => $texts ? " {$title}: ".Text::some($texts, self::NAMED).'.' : '';
                journal("{$drawing->title()}: Excel cədvəli yükləndi. {$merge->said()}".$list('Dəyişdi', $merge->corrections()).$list('Silindi', $merge->gone->map(fn (DrawingLine $line) => $line->about())->values()->all()), $drawing->project);
            }

            return $merge;
        });
    }

    /**
     * Everything that is done with a difference: the numbers must still be those that the person has looked at.
     *
     * @param  callable(Gap): void  $unchanged
     */
    private function about(Project $project, string $ref, callable $unchanged, callable $work): mixed
    {
        return Estimates::open($project, function () use ($project, $ref, $unchanged, $work) {
            $gap = (new DrawingCheck($project))->find($ref) ?? throw ValidationException::withMessages(['project' => 'Bu fərq artıq yoxdur: həcm düzəldilib və ya silinib.']);
            $result = $work($gap, fn () => $unchanged($gap));
            self::settle($project);

            return $result;
        });
    }

    /**
     * @param  array{decision: string, comment: ?string, cost?: ?string, responsible_id: int, due_on: ?string}  $data  without the cost from a person who does not see it
     * @param  callable(Gap): void  $unchanged  refuses if the numbers have changed in the meantime
     * @return bool false if the same has been decided already: the button was pressed twice
     */
    public function decide(Project $project, string $ref, array $data, User $user, callable $unchanged): bool
    {
        return $this->about($project, $ref, $unchanged, function (Gap $gap, callable $unchanged) use ($project, $data, $user) {
            $last = $gap->isChanged() ? null : $gap->last();
            $data += ['cost' => $last?->cost];
            if ($last && (clone $last)->fill($data)->isClean()) {
                return false;
            }
            $unchanged();
            if (! isset($gap->decisions()[$data['decision']])) {
                throw ValidationException::withMessages(['decision' => 'Bu fərq üçün belə qərar olmur. Siyahıdan başqasını seçin.']);
            }
            $this->remember($project, $gap, $data, $user);

            return true;
        });
    }

    private function remember(Project $project, Gap $gap, array $data, User $user): void
    {
        $row = Difference::create([
            ...$data, ...$gap->facts(), 'project_id' => $project->id, 'estimate_line_id' => $gap->isOutside() ? null : $gap->line->id, 'lines' => $gap->roots(),
            'source' => mb_substr($gap->source(), 0, 500), 'newest_line' => (int) EstimateLine::max('id'), 'decided_by' => $user->id, 'decided_at' => now(),
        ]);
        $gap->history->prepend($row);
        journal(($gap->isFromVisit() ? 'Baxışda aşkar edilən iş' : 'Cizgi ilə fərq').": {$gap->title()}. {$gap->summary()}. Qərar: ".Difference::DECISIONS[$row->decision], $project);
        if ($row->decision === Difference::OPEN) {
            Notices::tell('difference', $row->subject(), $project, [$row->responsible], $gap->notice());
        }
    }

    /**
     * Somebody has confirmed how many units of the drawing make how many units of the estimate. Until then nothing is compared.
     *
     * @param  array<int, array{per: string, factor: string}>  $factors  in the order of Gap::units()
     * @param  callable(Gap): void  $unchanged
     * @return bool false if the same has been confirmed already: the button was pressed twice
     */
    public function convert(Project $project, string $ref, array $factors, callable $unchanged): bool
    {
        return $this->about($project, $ref, $unchanged, function (Gap $gap, callable $unchanged) use ($project, $factors) {
            $units = $gap->units();
            $isKnown = fn (array $unit, array $said) => $unit[1] !== null && BigDecimal::of($unit[1])->isEqualTo($said['per']) && BigDecimal::of($unit[2])->isEqualTo($said['factor']);
            if (count($units) === count($factors) && ! in_array(false, array_map($isKnown, $units, $factors), true)) {
                return false;
            }
            $unchanged();
            foreach ($units as $index => [$unit]) {
                foreach ($gap->sources->filter(fn (DrawingLine $line) => $line->isIn($unit)) as $line) {
                    // Whoever confirms this has looked at both, so it is no guess any more which line it is.
                    $line->fill([...$factors[$index], 'factor_unit' => $gap->unit(), 'is_found' => false]);
                    if ($line->quantity !== null && $line->factorTo($gap->unit())->multipliedBy($line->quantity)->isGreaterThanOrEqualTo(Amount::LIMIT)) {
                        throw ValidationException::withMessages(["lines.{$index}.factor" => 'Həcm çox böyük alınır. Rəqəmi yoxlayın.']);
                    }
                    $line->save();
                }
                journal("{$gap->title()}: ".qty($factors[$index]['per'])." {$unit} = ".qty($factors[$index]['factor'])." {$gap->unit()} təsdiqləndi", $project);
            }

            return true;
        });
    }

    /**
     * What the estimate did not seem to have stands there under another name, or it is a part of a work that is there already and costs nothing more.
     *
     * @param  array<int>  $only  the volumes that this is true of; the others stay as they are
     * @param  callable(Gap): void  $unchanged
     * @return string what the difference is called now
     */
    public function link(Project $project, string $ref, EstimateLine $to, bool $isPart, array $only, User $user, callable $unchanged): string
    {
        return $this->about($project, $ref, $unchanged, function (Gap $gap, callable $unchanged) use ($project, $to, $isPart, $only, $user) {
            $unchanged();
            if (! $isPart && $gap->isFromVisit()) {
                throw ValidationException::withMessages(['project' => 'Baxışda aşkar edilən iş smetadakı həcmin üzərinə gəlir. O, ya başqa işin tərkibindədir, ya da ayrıca qərar tələb edir.']);
            }
            $lines = $gap->sources->filter(fn (DrawingLine $line) => in_array($line->id, $only, true))->values()->all() ?: throw ValidationException::withMessages(['ticked' => 'Ən azı bir həcmi seçin.']);
            foreach ($lines as $line) {
                $line->attach($to, $isPart);
            }
            self::recognize($project, $lines);
            array_walk($lines, fn (DrawingLine $line) => $line->save());
            $now = (new DrawingCheck($project))->find("c{$lines[0]->root()}");
            if ($isPart) {
                $this->remember($project, $now, ['decision' => 'included', 'responsible_id' => $user->id], $user);
            } else {
                journal("Cizgidəki “{$gap->name()}” smetada {$to->code()} {$to->name} mövqeyidir", $project);
            }

            return $now->ref;
        });
    }

    /**
     * It is not that line of the estimate after all. A second press finds nothing to take apart.
     *
     * @param  DrawingLine  $line  of the last version of its document
     * @param  callable  $unchanged  refuses if it has become another line of the estimate since the person has seen it
     */
    public function unlink(DrawingLine $line, callable $unchanged): void
    {
        $this->change($line->drawing, function () use ($line, $unchanged) {
            if ($to = $line->refresh()->estimateLine) {
                $unchanged();
                $line->detach();
                $line->save();
                journal(($line->drawing->isVisit() ? 'Baxışda aşkar edilən' : 'Cizgidəki')." “{$line->name}” artıq smetanın {$to->code()} {$to->name} mövqeyinə aid deyil", $line->drawing->project);
            }
        });
    }
}
