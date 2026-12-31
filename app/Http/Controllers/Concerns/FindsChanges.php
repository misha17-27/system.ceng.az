<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Change;
use App\Rules\Amount;
use App\Support\Change\ChangeCheck;
use App\Support\Change\Changes;
use Brick\Math\BigDecimal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** One request to change a contract, for every page and every button about it. A foreign project does not exist for this person. */
trait FindsChanges
{
    private function change(Request $request, int $id): Change
    {
        return Change::visibleTo($request->user())->with('project')->findOrFail($id);
    }

    /** For everything that writes: a closed project can only be read. */
    private function openChange(Request $request, int $id): Change
    {
        $change = $this->change($request, $id);
        $this->mustBeOpen($change->project);

        return $change;
    }

    /** What is decided stays as it is. */
    private function undecidedChange(Request $request, int $id): Change
    {
        $change = $this->openChange($request, $id);
        if (! $change->isOpen()) {
            throw new HttpResponseException($this->back($change)->with('warning', 'Sorğunun vəziyyəti: “'.Change::STATUSES[$change->status].'”. Onu indi dəyişmək olmaz.'));
        }

        return $change;
    }

    /** With "Dəyişmir" chosen, the number that the form itself has put into the box is only left over there. Another one was typed, and then one of the two is a mistake. */
    private function dropLeftOver(Request $request, string $box, BigDecimal|int|null $shown): void
    {
        if ($shown !== null && $request->input('way') === 'same' && Amount::parse($request->input($box))?->isEqualTo($shown)) {
            $request->merge([$box => null]);
        }
    }

    private function back(Change $change): RedirectResponse
    {
        return redirect()->route('changes.show', $change->id);
    }

    /** Whoever sends it to the customer or puts it into force has to have seen what that is. */
    private function unchanged(Request $request): callable
    {
        return function (ChangeCheck $check) use ($request): void {
            if ($request->input('version') !== $check->mark()) {
                throw ValidationException::withMessages(['project' => Changes::MOVED]);
            }
        };
    }
}
