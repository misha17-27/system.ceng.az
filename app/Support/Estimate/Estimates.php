<?php

namespace App\Support\Estimate;

use App\Models\Accrual;
use App\Models\ChangeLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\EstimateVersion;
use App\Models\ExtraMaterial;
use App\Models\ImportDraft;
use App\Models\PriceChange;
use App\Models\Project;
use App\Models\User;
use App\Support\Drawing\Drawings;
use App\Support\Drawing\Gap;
use App\Support\Files;
use App\Support\Notices;
use App\Support\Schedule\Planning;
use App\Support\Tender\Tenders;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** What happens to an estimate once it is here: lines typed by hand, purchase and labour prices with their history, earlier versions. */
class Estimates
{
    private const LINE = ['site_id', 'position', 'seq', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'sale_price', 'purchase_price', 'labor_price'];

    /** Where a line of the estimate can be met, and how that is called. */
    private const OPERATIONS = [
        'material_request_lines' => 'sifariş', 'receipt_lines' => 'qəbul', 'invoice_lines' => 'invoys', 'report_materials' => 'istifadə', 'report_works' => 'görülən iş', 'expenses' => 'xərc',
        'schedule_tasks' => 'qrafik', 'schedule_materials' => 'qrafik', 'approval_items' => 'təsdiq sorğusu', 'transfers' => 'material köçürməsi',
        'deals' => 'razılaşma', 'accrual_shares' => 'hesablama', 'invoice_line_labours' => 'montaj',
    ];

    /** Somebody has asked for the material, or it has come. */
    public const SUPPLIED = ['sifariş', 'qəbul', 'invoys', 'istifadə'];

    /** What a line without material cannot have. */
    public const WITH_MATERIAL = [...self::SUPPLIED, 'təsdiq sorğusu', 'material köçürməsi'];

    /** An estimate without a file: a private customer often has none. Pressing the button twice makes one. */
    public function blank(Project $project, User $user, array $info): Estimate
    {
        return Tenders::change($project, function () use ($project, $user, $info) {
            if ($known = $project->estimates()->firstWhere('form_key', $info['form_key'])) {
                return $known;
            }
            $this->mustBeFree($project, $info['number']);
            $estimate = Estimate::create([...$info, 'project_id' => $project->id, 'user_id' => $user->id, 'file' => '']);
            journal("Smeta yaradıldı: {$estimate->number}", $project);

            return $estimate;
        });
    }

    /** Somebody may have taken the number while the form was on its way. */
    private function mustBeFree(Project $project, string $number, ?Estimate $except = null): void
    {
        if ($project->estimates()->where('number', $number)->whereKeyNot($except?->id)->exists()) {
            throw ValidationException::withMessages(['number' => Estimate::TAKEN]);
        }
    }

    /**
     * The number, the day and the VAT of an estimate typed in by hand.
     *
     * @param  callable  $unchanged  refuses if someone else has saved them in the meantime
     */
    public function describe(Estimate $estimate, array $info, callable $unchanged): void
    {
        self::byHand($estimate, function () use ($estimate, $info, $unchanged) {
            $unchanged();
            $this->mustBeFree($estimate->project, $info['number'], $estimate);
            $before = collect([$estimate->number, $estimate->dated_on?->format('d.m.Y'), $estimate->vat])->filter()->implode(', ');
            $estimate->fill($info);
            if ($estimate->isDirty()) {
                $estimate->save();
                journal("Smeta {$estimate->number}: nömrə, tarix və ya ƏDV düzəldildi. Əvvəl: {$before}", $estimate->project);
            }
        });
    }

    /** Lines are typed until a version comes from a file, and that may have happened while this form was on its way. */
    private static function byHand(Estimate $estimate, callable $work): mixed
    {
        return Tenders::change($estimate->project, function () use ($estimate, $work) {
            if (! $estimate->refresh()->isHandmade()) {
                throw ValidationException::withMessages(['project' => Estimate::FROM_FILE]);
            }

            return $work();
        });
    }

    /** Pressing the button twice adds one line: the very same work is not in one estimate twice in a row. */
    public function add(Estimate $estimate, array $data): EstimateLine
    {
        return self::byHand($estimate, function () use ($estimate, $data) {
            $last = $estimate->lines()->reorder()->orderByDesc('position')->first();
            if ($last && $this->fill(clone $last, $data)->isClean()) {
                return $last;
            }
            $line = $this->fill(new EstimateLine, $data);
            $line->forceFill([
                'estimate_id' => $estimate->id, 'position' => ($last?->position ?? 0) + 1,
                'seq' => $this->nextNumber($estimate, (int) $data['site_id']),
            ])->save();
            journal("Smeta {$estimate->number}: {$line->code()} əlavə edildi", $estimate->project);
            Drawings::follow($estimate->project);

            return $line;
        });
    }

    private function nextNumber(Estimate $estimate, int $site): string
    {
        return (string) ($estimate->lines()->reorder()->where('site_id', $site)->pluck('seq')->max(fn (string $seq) => (int) $seq) + 1);
    }

    private function fill(EstimateLine $line, array $data): EstimateLine
    {
        return $line->forceFill(collect($data)->only(['site_id', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'note', 'sale_price', 'purchase_price', 'labor_price'])->all());
    }

    /** @param callable $unchanged refuses if someone else has saved this line in the meantime */
    public function change(EstimateLine $line, array $data, User $user, callable $unchanged): void
    {
        $estimate = $line->estimate;
        self::byHand($estimate, function () use ($estimate, $line, $data, $user, $unchanged) {
            if ($this->fill(clone $line->refresh(), $data)->isDirty()) {
                $unchanged();
            }
            if ((int) $data['site_id'] !== $line->site_id) {
                // In another building the number may be taken already.
                $line->seq = $this->nextNumber($estimate, (int) $data['site_id']);
            }
            $before = $line->replicate();
            $this->fill($line, $data);
            if ($line->isDirty()) {
                $line->save();
                $this->remember([[$line->id, $before, $line]], $user);
                journal("Smeta {$estimate->number}: {$line->refresh()->code()} dəyişdirildi", $estimate->project);
                Drawings::follow($estimate->project);
            }
        });
    }

    /** Only while the tender is in work. The versions of the offer that were approved with it have a copy of their own. */
    public function remove(Estimate $estimate): void
    {
        Tenders::change($estimate->project, function () use ($estimate) {
            // A colleague may be comparing a new file with it at this moment.
            $files = $estimate->versions()->pluck('file')->push($estimate->file)->merge(ImportDraft::where('estimate_id', $estimate->id)->pluck('file'))->filter()->unique()->values()->all();
            Drawings::release($estimate->project, EstimateLine::where('estimate_id', $estimate->id)->pluck('id')->all());
            // The former versions hold on to the lines, so they go first.
            $estimate->versions()->reorder()->delete();
            EstimateLine::where('estimate_id', $estimate->id)->delete();
            $estimate->delete();
            Drawings::follow($estimate->project);
            Files::remove($files);
            journal("Smeta silindi: {$estimate->number}", $estimate->project);
        });
    }

    public function drop(EstimateLine $line): void
    {
        self::byHand($line->estimate, function () use ($line) {
            journal("Smeta {$line->estimate->number}: {$line->code()} silindi", $line->estimate->project);
            Drawings::release($line->estimate->project, [$line->id]);
            $line->delete();
            Drawings::follow($line->estimate->project);
        });
    }

    /**
     * Purchase and labour prices of the plan. The sale price does not depend on them and stays as it is.
     *
     * @param  array<int, array{purchase_price: ?string, labor_price: ?string}>  $prices  by line
     * @param  callable(Collection): void  $unchanged
     * @return int how many lines have changed
     */
    public function setCosts(Estimate $estimate, array $prices, User $user, callable $unchanged): int
    {
        return $estimate->project->exclusively(function () use ($estimate, $prices, $user, $unchanged) {
            if ($estimate->project->refresh()->status === 'lost') {
                throw ValidationException::withMessages(['project' => $estimate->project->tender->locked()]);
            }
            $lines = $estimate->lines()->whereKey(array_keys($prices))->get();
            $unchanged($lines);
            $changed = [];
            foreach ($lines as $line) {
                $before = $line->replicate();
                if ($line->forceFill($prices[$line->id])->isDirty()) {
                    $changed[] = [$line->id, $before, $line];
                }
            }
            rewrite('estimate_lines', array_map(fn (array $change) => $change[2]->getAttributes(), $changed));
            $this->remember($changed, $user);
            if ($changed) {
                journal("Smeta {$estimate->number}: ".count($changed).' mövqenin alış və ya işçilik qiyməti dəyişdirildi', $estimate->project);
            }

            return count($changed);
        }, warns: false);
    }

    /** @param array<array{int, EstimateLine, object}> $changed line, as it was, as it is */
    private function remember(array $changed, User $user): void
    {
        $rows = [];
        foreach ($changed as [$id, $before, $after]) {
            foreach (array_keys(PriceChange::FIELDS) as $field) {
                if ($before->$field !== $after->$field) {
                    $rows[] = ['estimate_line_id' => $id, 'field' => $field, 'old_price' => $before->$field, 'new_price' => $after->$field, 'user_id' => $user->id, 'created_at' => now()];
                }
            }
        }
        foreach (array_chunk($rows, 200) as $chunk) {
            PriceChange::insert($chunk);
        }
    }

    /**
     * A corrected file takes the place of the present version. A line that is still there stays the same line,
     * and with it stays whatever was asked for, received or done. A line that is gone only leaves the plan.
     * What was signed with the customer does not change like this: see App\Support\Change\Changes::fromFile().
     *
     * @param  array{dated_on: ?string, note: ?string}  $about
     * @param  callable(EstimateChanges): void  $unchanged  refuses if it is not the comparison the person has looked at
     * @return ?EstimateChanges null if this file has been saved already
     */
    public function renew(Estimate $estimate, ImportDraft $draft, User $user, array $about, callable $unchanged): ?EstimateChanges
    {
        return self::open($estimate->project, function () use ($estimate, $draft, $user, $about, $unchanged) {
            if (! $draft = ImportDraft::find($draft->id)) {
                return null;
            }
            $changes = new EstimateChanges($estimate->refresh(), $draft);
            $unchanged($changes);
            if ($changes->needsRequest()) {
                throw ValidationException::withMessages(['project' => Estimate::AGREED.' “Dəyişiklik sorğusu aç” düyməsini basın.']);
            }
            if ($problem = $changes->problems()[0] ?? null) {
                throw ValidationException::withMessages(['project' => $problem]);
            }
            if ($changes->isEmpty()) {
                throw ValidationException::withMessages(['project' => 'Bu fayl smetada heç nəyi dəyişmir.']);
            }
            self::archive($estimate, $user);
            $this->replace($estimate, $changes, $user);
            $estimate->forceFill([...$about, 'version' => $estimate->version + 1, 'origin' => 'update', 'file' => EstimateImporter::keep($draft)])->save();
            ImportDraft::whereKey($draft->id)->delete();
            Files::remove([$draft->file]);
            journal("Smeta {$estimate->number}: versiya {$estimate->version} saxlanıldı. {$changes->summary()}".($about['note'] ? ". {$about['note']}" : ''), $estimate->project);
            Drawings::follow($estimate->project);
            Notices::surplus($estimate->project, $changes->smaller());
            // What is left to do about the masters is called after their works.
            Project::labourChanged();

            return $changes;
        });
    }

    /**
     * An approved change of the contract makes the next version: other volumes and sale prices of its own lines, new lines at the end, and without those that it takes out. What a purchase or the labour costs stays as it is.
     * Called inside the operation that approves it. The drawings follow once all the estimates are ready, see Drawings::follow().
     *
     * @param  Collection<int, ChangeLine>  $rows  of this estimate, as they are in the database
     * @return array<int, int> the lines that the change has made or brought back, by row
     */
    public static function amend(Estimate $estimate, Collection $rows, User $user, string $note): array
    {
        self::archive($estimate, $user);
        $next = $estimate->version + 1;
        $all = DB::table('estimate_lines')->where('estimate_id', $estimate->id);
        $known = EstimateLine::whereIntegerInRaw('id', $rows->pluck('estimate_line_id')->filter()->unique()->all())->where('estimate_id', $estimate->id)->get()->keyBy('id');
        // Before the new ones come: what is younger than this line may be its heir, see Drawings.
        $all->clone()->whereIntegerInRaw('id', $rows->where('what', 'remove')->pluck('estimate_line_id'))->update(['removed_in' => $next, 'removed_after' => EstimateLine::max('id')]);
        // A number is never given twice, not even that of a line that is gone.
        [$last, $taken, $position] = [[], [], $first = (int) $all->clone()->max('position')];
        foreach ($all->clone()->get(['site_id', 'seq', 'removed_in']) as $line) {
            $last[$line->site_id] = max($last[$line->site_id] ?? 0, (int) $line->seq);
            $line->removed_in === null && $taken["{$line->site_id} {$line->seq}"] = true;
        }
        [$new, $numbers, $made] = [[], [], []];
        foreach ($rows->where('what', '!=', 'remove') as $row) {
            $line = $row->estimate_line_id ? $known[$row->estimate_line_id] : null;
            if (! $line) {
                $seq = (string) $last[$row->site_id] = ($last[$row->site_id] ?? 0) + 1;
                $numbers["{$row->site_id} {$seq}"] = $row->id;
                $new[] = ['estimate_id' => $estimate->id, 'position' => ++$position, 'seq' => $seq, ...$row->only(ChangeLine::LINE)];
            } elseif ($line->isRemoved()) {
                $seq = isset($taken["{$line->site_id} {$line->seq}"]) ? (string) $last[$line->site_id] = $last[$line->site_id] + 1 : $line->seq;
                // Another line that had the same number may come back with it.
                $taken["{$line->site_id} {$seq}"] = true;
                $line->forceFill(['removed_in' => null, 'removed_after' => null, 'seq' => $seq, 'position' => ++$position, 'quantity' => $row->quantity, 'sale_price' => $row->sale_price]);
                $made[$row->id] = $line->id;
            } else {
                // It may have two rows: less of it, and that at another price.
                $line->forceFill($row->what === 'price' ? ['sale_price' => $row->sale_price] : ['quantity' => (string) $line->plan()->plus($row->quantity)]);
            }
        }
        foreach (array_chunk($new, 200) as $chunk) {
            EstimateLine::insert($chunk);
        }
        rewrite('estimate_lines', $known->filter->isDirty()->map->getAttributes()->values()->all());
        foreach ($new ? $all->clone()->where('position', '>', $first)->get(['id', 'site_id', 'seq']) : [] as $line) {
            // A line that has come back stands there as well, and it is known already.
            isset($numbers["{$line->site_id} {$line->seq}"]) && $made[$numbers["{$line->site_id} {$line->seq}"]] = $line->id;
        }
        $estimate->forceFill(['version' => $next, 'origin' => 'change', 'dated_on' => today(), 'note' => $note])->save();

        return $made;
    }

    /** What belongs to an estimate changes while the project is open, and in a tender until the customer has answered. @param bool $warns see Project::exclusively() */
    public static function open(Project $project, callable $work, bool $warns = true): mixed
    {
        return $project->isTender() ? Tenders::change($project, $work) : $project->exclusively($work, $warns);
    }

    /** @return Collection<string, int> the buildings of the project by code, together with those that the file brings */
    public static function build(EstimateChanges $changes): Collection
    {
        $project = $changes->estimate->project;
        foreach ($changes->newSites() as $code => $name) {
            $project->sites()->firstOrCreate(['code' => (string) $code], ['name' => $name]);
        }

        return $project->sites()->pluck('id', 'code');
    }

    private function replace(Estimate $estimate, EstimateChanges $changes, User $user): void
    {
        $sites = self::build($changes);
        $lines = DB::table('estimate_lines')->where('estimate_id', $estimate->id);
        Planning::leftOut($estimate->project, $gone = $changes->removed()->modelKeys());
        $lines->clone()->whereIntegerInRaw('id', $gone)->update(['removed_in' => $estimate->version + 1, 'removed_after' => EstimateLine::max('id')]);
        // A number can pass from one line to another, so first all of them give up the old ones.
        $numbered = array_filter($changes->pairs(), fn (int $id, int $index) => $changes->line($index)->seq !== $changes->rows[$index]['seq'], ARRAY_FILTER_USE_BOTH);
        $moved = array_keys(array_filter($changes->left(), fn (string $seq, int $id) => $changes->lines[$id]->seq !== $seq, ARRAY_FILTER_USE_BOTH));
        $lines->clone()->whereIntegerInRaw('id', [...$numbered, ...$moved])->update(['seq' => DB::raw("'~' || id")]);
        $new = $kept = $changed = [];
        foreach ($changes->rows as $index => $row) {
            $place = ['seq' => $row['seq'], 'position' => $index + 1, 'removed_in' => null, 'removed_after' => null];
            $values = [...$changes->after($index), ...$place, 'estimate_id' => $estimate->id];
            if (! $line = $changes->line($index)) {
                $new[] = [...$values, 'site_id' => $sites[$row['site']]];
            } elseif ($changes->differences($index) || $line->only(array_keys($place)) !== $place) {
                $kept[] = [...$values, 'site_id' => $line->site_id, 'id' => $line->id];
                $changed[] = [$line->id, $line, (object) $values];
            }
        }
        $position = 1 + (int) array_key_last($changes->rows);
        foreach ($changes->left() as $id => $seq) {
            $line = $changes->lines[$id];
            $kept[] = [...$line->only(array_keys(EstimateChanges::FIELDS)), 'seq' => $seq, 'position' => ++$position, 'removed_in' => null, 'removed_after' => null, 'estimate_id' => $estimate->id, 'site_id' => $line->site_id, 'id' => $id];
        }
        foreach (array_chunk($new, 200) as $chunk) {
            EstimateLine::insert($chunk);
        }
        rewrite('estimate_lines', $kept);
        $this->remember($changed, $user);
    }

    /**
     * @param  array<int>  $lineIds
     * @return array<int, list<string>> what has been done on these lines, in words
     */
    public static function operations(array $lineIds): array
    {
        $found = [];
        foreach (self::OPERATIONS as $table => $name) {
            $papers = DB::table($table)->whereIntegerInRaw('estimate_line_id', $lineIds);
            match ($table) {
                'material_request_lines' => $papers->where('status', '!=', 'cancelled'),
                'schedule_tasks' => $papers->whereNull('removed_in'),
                'approval_items' => $papers->whereExists(fn (Builder $question) => $question->from('approvals')->whereColumn('approvals.id', 'approval_id')->where('status', '!=', 'cancelled')),
                // Two long lists for the two columns of one index would make SQLite try every pair of them.
                'schedule_materials' => $papers->whereExists(fn (Builder $task) => $task->from('schedule_tasks')->whereColumn('schedule_tasks.id', 'task_id')->whereNull('removed_in')),
                // Where only the work is in the invoice of a supplier, no material has come.
                'invoice_lines' => $papers->where('is_labour', false),
                'invoice_line_labours' => $papers->union(DB::table('invoice_lines')->whereIntegerInRaw('estimate_line_id', $lineIds)->where('is_labour', true)->select('estimate_line_id')),
                'accrual_shares' => $papers->whereNull('replaced_at')->whereExists(fn (Builder $accrual) => $accrual->from('accruals')->whereColumn('accruals.id', 'accrual_id')->whereIn('status', Accrual::LIVE)),
                // The place where the material arrives counts as well as the one that it leaves. What was cancelled has lain there: only what nobody has allowed has moved nothing.
                'transfers' => $papers->whereNotIn('status', $idle = ['refused', 'withdrawn'])->union(DB::table('transfers')->whereIntegerInRaw('to_line_id', $lineIds)->whereNotIn('status', $idle)->select('to_line_id')),
                default => null,
            };
            foreach ($papers->distinct()->pluck('estimate_line_id') as $id) {
                $found[$id][$name] = $name;
            }
        }

        return array_map(array_values(...), $found);
    }

    /** Puts the estimate away as it is now. The lines themselves stay: requests, receipts and reports hold on to them. */
    public static function archive(Estimate $estimate, User $user): void
    {
        $version = new EstimateVersion;
        $version->forceFill(['estimate_id' => $estimate->id, ...$estimate->only(['version', 'origin', 'file', 'dated_on', 'note']), 'user_id' => $user->id])->save();
        DB::table('estimate_version_lines')->insertUsing(['estimate_version_id', 'estimate_line_id', ...self::LINE], $estimate->lines()->reorder()->toBase()->selectRaw("{$version->id} as estimate_version_id")->addSelect(['id', ...self::LINE]));
    }

    /**
     * How much of it the first version had, if that is not what the estimate has now. For the one position that somebody has chosen: it asks the database.
     *
     * @param  EstimateLine|ExtraMaterial|Gap|null  $item  only the first of them stands in an estimate
     */
    public static function atFirst(?object $item): ?string
    {
        if (! $item instanceof EstimateLine || $item->estimate->version === 1) {
            return null;
        }
        $first = DB::table('estimate_version_lines')->where('estimate_line_id', $item->id)
            ->whereIn('estimate_version_id', fn (Builder $query) => $query->from('estimate_versions')->where('estimate_id', $item->estimate_id)->where('version', 1)->select('id'))->value('quantity');
        if ($first === null) {
            return 'yox idi';
        }

        // Its unit is the same: another one makes another line, see EstimateChanges.
        return decimal($first)->isEqualTo($item->plan()) ? null : qty(decimal($first))." {$item->unit}";
    }

    /** The lines of an earlier version, by the names the present ones have. */
    public static function linesOf(EstimateVersion $version): Collection
    {
        return EstimateLine::hydrate(DB::table('estimate_version_lines')->where('estimate_version_id', $version->id)->orderBy('position')->get(['estimate_line_id as id', ...self::LINE])->all());
    }
}
