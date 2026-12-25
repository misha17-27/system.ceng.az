<?php

namespace App\Http\Controllers\Concerns;

use App\Models\EstimateLine;
use App\Models\Site;
use App\Support\Text;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A long list of lines with boxes for prices. The search and the pages belong to the same form as the boxes:
 * whatever is pressed, what has been typed is saved first, and only then the list goes on.
 */
trait PricesLines
{
    /** Each line has a box to type in, and a phone cannot open thousands of them at once. */
    private const LINES = 100;

    /** What the list shows: from the address line or from the form that was opened with it. What is being looked for next has its own boxes. */
    private function filter(Request $request, string $boxes = ''): array
    {
        $text = fn (string $key) => is_string($request->input($boxes.$key)) ? trim(mb_substr($request->input($boxes.$key), 0, 100)) : '';

        return array_filter(['q' => $text('q'), 'bina' => $text('bina'), 'natamam' => $text('natamam')], fn (string $value) => $value !== '');
    }

    /**
     * @param  Collection<int, Site>  $sites
     * @param  Closure(object): bool  $lacks  whether the price is missing
     * @return Closure(object): bool what the filter lets through
     */
    private function chosen(array $filter, Collection $sites, Closure $lacks): Closure
    {
        $codes = $sites->pluck('code', 'id');
        $words = collect(array_filter(explode(' ', Text::fold($filter['q'] ?? ''))));

        return fn (object $line) => (! isset($filter['bina']) || $codes[$line->site_id] === $filter['bina']) && (! isset($filter['natamam']) || $lacks($line))
            && ($words->isEmpty() || $words->every(fn (string $word) => str_contains(Text::fold(EstimateLine::codeOf($codes[$line->site_id], $line->seq)." {$line->name} {$line->spec} {$line->section}"), $word)));
    }

    /** What the list shows after the button: the same, all of it, only what has no price yet, or what was typed in the search boxes. */
    private function nextFilter(Request $request): array
    {
        return match (true) {
            $request->input('action') === 'clear' => [],
            $request->input('action') === 'missing' => ['natamam' => '1'],
            ! in_array($request->input('action'), ['next', 'back', 'count'], true) && $request->has('yeni_q') => $this->filter($request, 'yeni_'),
            default => $this->filter($request),
        };
    }

    /**
     * Lines that have just got their price may have left the list, so the next page is not simply the next number.
     *
     * @param  Collection<int, int>  $all  every line in its order
     * @param  Collection<int, int>  $found  those that the list shows now
     * @param  array<int>  $typed  those that were on the page
     * @return array<string, int|string> filter and page for the address
     */
    private function onward(Request $request, Collection $all, Collection $found, array $typed): array
    {
        $filter = $this->nextFilter($request);
        $places = $all->flip();
        $found = $found->map(fn (int $line) => $places[$line]);
        $seen = $places->only($typed);
        // Asked once: there are thousands of lines, and a hundred of them on the page.
        [$top, $bottom] = [$seen->min(), $seen->max()];
        $first = match (true) {
            $filter !== $this->filter($request) => 0,
            $request->input('action') === 'next' && $seen->isNotEmpty() => $found->filter(fn (int $place) => $place <= $bottom)->count(),
            $request->input('action') === 'back' && $seen->isNotEmpty() => $found->filter(fn (int $place) => $place < $top)->count() - 1,
            default => ($request->integer('sehife') - 1) * self::LINES,
        };
        $page = intdiv(max(0, min($first, $found->count() - 1)), self::LINES) + 1;

        return [...$filter, ...$page > 1 ? ['sehife' => $page] : []];
    }

    /** Somebody who only turns the page or looks for a line is not told that nothing has changed. */
    private function onTheWay(Request $request): bool
    {
        return in_array($request->input('action'), ['next', 'back', 'find', 'clear', 'missing'], true);
    }
}
