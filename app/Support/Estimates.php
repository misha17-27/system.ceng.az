<?php

namespace App\Support;

use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\EstimateVersion;
use App\Models\PriceChange;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** What happens to an estimate once it is here: lines typed by hand, purchase and labour prices with their history, earlier versions. */
class Estimates
{
    private const LINE = ['site_id', 'position', 'seq', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'sale_price', 'purchase_price', 'labor_price'];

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
        Tenders::change($estimate->project, function () use ($estimate, $info, $unchanged) {
            $estimate->refresh();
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

    /** Pressing the button twice adds one line: the very same work is not in one estimate twice in a row. */
    public function add(Estimate $estimate, array $data): EstimateLine
    {
        return Tenders::change($estimate->project, function () use ($estimate, $data) {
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

            return $line;
        });
    }

    private function nextNumber(Estimate $estimate, int $site): string
    {
        return (string) ($estimate->lines()->reorder()->where('site_id', $site)->pluck('seq')->max(fn (string $seq) => (int) $seq) + 1);
    }

    private function fill(EstimateLine $line, array $data): EstimateLine
    {
        return $line->forceFill(collect($data)->only(['site_id', 'section', 'name', 'spec', 'kind', 'unit', 'quantity', 'sale_price', 'purchase_price', 'labor_price'])->all());
    }

    /** @param callable $unchanged refuses if someone else has saved this line in the meantime */
    public function change(EstimateLine $line, array $data, User $user, callable $unchanged): void
    {
        $estimate = $line->estimate;
        Tenders::change($estimate->project, function () use ($estimate, $line, $data, $user, $unchanged) {
            $line->refresh();
            $unchanged();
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
            }
        });
    }

    /** Only while the tender is in work. The versions of the offer that were approved with it have a copy of their own. */
    public function remove(Estimate $estimate): void
    {
        Tenders::change($estimate->project, function () use ($estimate) {
            $estimate->lines()->reorder()->delete();
            $estimate->delete();
            if (! $estimate->isHandmade()) {
                DB::afterCommit(fn () => Storage::delete($estimate->file));
            }
            journal("Smeta silindi: {$estimate->number}", $estimate->project);
        });
    }

    public function drop(EstimateLine $line): void
    {
        Tenders::change($line->estimate->project, function () use ($line) {
            journal("Smeta {$line->estimate->number}: {$line->code()} silindi", $line->estimate->project);
            $line->delete();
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
                $line->forceFill($prices[$line->id]);
                if ($line->isDirty()) {
                    $line->save();
                    $changed[] = [$line->id, $before, $line];
                }
            }
            $this->remember($changed, $user);
            if ($changed) {
                journal("Smeta {$estimate->number}: ".count($changed).' mövqenin alış və ya işçilik qiyməti dəyişdirildi', $estimate->project);
            }

            return count($changed);
        });
    }

    /** @param array<array{int, EstimateLine, EstimateLine}> $changed line, as it was, as it is */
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

    /** Puts the estimate away as it is now. The lines themselves stay: requests, receipts and reports hold on to them. */
    public static function archive(Estimate $estimate, User $user): void
    {
        $version = new EstimateVersion;
        $version->forceFill(['estimate_id' => $estimate->id, 'version' => $estimate->version, 'origin' => $estimate->origin, 'user_id' => $user->id])->save();
        DB::table('estimate_version_lines')->insertUsing(['estimate_version_id', 'estimate_line_id', ...self::LINE], $estimate->lines()->reorder()->toBase()->selectRaw("{$version->id} as estimate_version_id")->addSelect(['id', ...self::LINE]));
    }

    /** The lines of an earlier version, by the names the present ones have. */
    public static function linesOf(EstimateVersion $version): Collection
    {
        return EstimateLine::hydrate(DB::table('estimate_version_lines')->where('estimate_version_id', $version->id)->orderBy('position')->get(['estimate_line_id as id', ...self::LINE])->all());
    }
}
