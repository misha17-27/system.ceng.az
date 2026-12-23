<?php

namespace App\Http\Middleware;

use App\Support\Money;
use App\Support\Notices;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Nothing runs here at night: the first page that a person who pays opens in a day brings the reminders up to date. */
class RemindOfPayments
{
    public function handle(Request $request, Closure $next): Response
    {
        $today = today()->format('Y-m-d');
        if ($request->isMethod('get') && $request->user()?->editsMoney() && $request->session()->get('reminded_on') !== $today) {
            // A reminder that could not be written must not keep anyone from the page. The next page tries again.
            rescue(function () use ($request, $today) {
                Money::exclusively(fn () => Notices::payments());
                $request->session()->put('reminded_on', $today);
            });
        }

        return $next($request);
    }
}
