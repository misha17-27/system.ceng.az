<?php

namespace App\Support\Change;

use App\Models\ChangeLine;
use App\Models\Estimate;
use App\Models\EstimateLine;
use App\Models\EstimateVersion;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The rows of a request as people read them. A person has said one thing about a line, "20 less, and the rest at 27", and it may have become two rows: here they are one again,
 * with how much there is by the contract, how much now and how much there will be.
 */
class ChangeTable
{
    /** @return Collection<int, Entry> in the order of the estimates, and what has no place there yet comes last */
    public static function of(ChangeSums $sums): Collection
    {
        $entries = [];
        // A part that goes on at another price is a line of its own.
        foreach ($sums->rows->groupBy(fn (ChangeLine $row) => $row->isNew() ? "row {$row->id}" : $row->estimate_line_id) as $rows) {
            $entries[] = new Entry($rows, $sums->change);
        }
        usort($entries, fn (Entry $one, Entry $other) => $one->place() <=> $other->place());

        return collect($entries);
    }

    /**
     * How much of these lines the contract was signed for, and at what price.
     *
     * @param  iterable<?EstimateLine>  $lines  each with its estimate
     * @return array<int, array{BigDecimal, ?string}> by line. What the contract did not have is missing
     */
    public static function signed(iterable $lines): array
    {
        $lines = collect($lines)->filter()->keyBy('id');
        $estimates = $lines->pluck('estimate')->keyBy('id');
        if ($estimates->isEmpty()) {
            return [];
        }
        $versions = EstimateVersion::whereIntegerInRaw('estimate_id', $estimates->keys())->orderBy('version')->get(['id', 'estimate_id', 'version', 'origin'])->groupBy('estimate_id');
        $signed = $kept = [];
        foreach ($estimates as $id => $estimate) {
            $version = self::agreed($estimate, $versions->get($id) ?? collect());
            if ($version !== $estimate->version) {
                $kept[] = $versions->get($id)?->firstWhere('version', $version)?->id;

                continue;
            }
            // Nothing was put away since then: what stands in the estimate is what was signed.
            foreach ($lines->where('estimate_id', $id)->reject(fn (EstimateLine $line) => $line->isRemoved()) as $line) {
                $signed[$line->id] = [$line->plan(), $line->sale_price];
            }
        }
        $rows = array_filter($kept) ? DB::table('estimate_version_lines')->whereIn('estimate_version_id', array_filter($kept))->whereIntegerInRaw('estimate_line_id', $lines->keys())->get(['estimate_line_id', 'quantity', 'sale_price']) : [];
        foreach ($rows as $row) {
            $signed[$row->estimate_line_id] = [decimal($row->quantity), $row->sale_price === null ? null : (string) decimal($row->sale_price)];
        }

        return $signed;
    }

    /** The version that belongs to the contract. Where the estimate came later than the contract, it is what stood there before the first approved request. */
    private static function agreed(Estimate $estimate, Collection $versions): int
    {
        $first = $versions->pluck('origin', 'version')->put($estimate->version, $estimate->origin)->filter(fn (string $origin) => $origin === 'change')->keys()->min();

        return $estimate->agreed_version ?? ($first === null ? $estimate->version : $first - 1);
    }
}
