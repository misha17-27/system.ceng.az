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
            throw new HttpResponseException($this->back($change)->with('warning', 'Sorğunun vəziyyəti: “'.Change::STATUSES[$change->status].'”. Onu indi dəyişmək olmaz.'.$this->typedLine($request)));
        }

        return $change;
    }

    /** With "Dəyişmir" or the sum of the rows chosen, the number that the form itself has put into the box is only left over there. Another one was typed, and then one of the two is a mistake. */
    private function dropLeftOver(Request $request, string $box, BigDecimal|int|null $shown): void
    {
        if ($shown !== null && in_array($request->input('way'), ['same', 'rows'], true) && Amount::parse($request->input($box))?->isEqualTo($shown)) {
            $request->merge([$box => null]);
        }
    }

    /** What was typed while a colleague was quicker: a new line, or another sum with its reason. Of a line that is there already only a number is lost. */
    private function typedLine(Request $request): string
    {
        $typed = $request->isMethod('get') ? $request->old() : $request->all();
        $sum = blank($typed['amount'] ?? null) ? '' : (['more' => '+', 'less' => '-'][$typed['way'] ?? ''] ?? '')."{$typed['amount']} AZN";

        return match (true) {
            filled($typed['name'] ?? null) => $this->unsaved($request),
            $sum !== '' => " Yazdığınız məbləğ saxlanılmadı: {$sum}".(blank($typed['amount_reason'] ?? null) ? '' : ", “{$typed['amount_reason']}”").'.',
            default => '',
        };
    }

    private function back(Change $change): RedirectResponse
    {
        return redirect()->route('changes.show', $change->id);
    }

    /**
     * Gives it back or ends it, for a reason. While somebody was typing that, the customer may have answered: then they have to look again.
     *
     * @param  string  $action  giveBack, refuse or withdraw, see Changes
     */
    private function sayWhy(Request $request, Change $change, string $action, string $bag): bool
    {
        $reason = $this->reason($request, $bag);
        $unchanged = function () use ($request, $change): void {
            if ($request->input('version') !== Changes::stands($change)) {
                throw ValidationException::withMessages(['reason' => 'Siz yazarkən sorğunun vəziyyəti dəyişib və ya sifarişçi cavab verib. Yuxarıda indiki vəziyyətə baxın, lazımdırsa, yenidən basın.']);
            }
        };

        return $this->inBag($bag, fn () => $this->changes->{$action}($change, $request->user(), $reason, $unchanged));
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
