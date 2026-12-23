<?php

namespace App\Http\Middleware;

use App\Support\Money;
use App\Support\Notices;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Nothing runs here at night: the first page that a person opens in a day brings the reminders of their work up to date. */
class RemindOfDates
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('get') && $user = $request->user()) {
            $this->once($request, 'reminded_on', $user->editsMoney(), fn () => Money::exclusively(fn () => Notices::payments()));
            $this->once($request, 'tenders_on', $user->seesTenders(), fn () => DB::transaction(fn () => Notices::tenders()));
        }

        return $next($request);
    }

    private function once(Request $request, string $mark, bool $concerns, callable $remind): void
    {
        $today = today()->format('Y-m-d');
        if ($concerns && $request->session()->get($mark) !== $today) {
            // A reminder that could not be written must not keep anyone from the page. The next page tries again.
            rescue(function () use ($request, $mark, $today, $remind) {
                $remind();
                $request->session()->put($mark, $today);
            });
        }
    }
}
