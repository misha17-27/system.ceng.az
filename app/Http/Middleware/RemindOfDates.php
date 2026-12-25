<?php

namespace App\Http\Middleware;

use App\Support\Notices;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Nothing runs here at night: the first page that a person opens in a day brings the reminders of their work up to date. */
class RemindOfDates
{
    public function handle(Request $request, Closure $next): Response
    {
        $today = today()->format('Y-m-d');
        // A photo is no page, and does not write into the session that this has been done.
        $isPage = $request->isMethod('get') && ! StartSession::onlyReads($request) && $request->user();
        foreach ($isPage ? Notices::daily($request->user()) : [] as $mark => $remind) {
            if ($request->session()->get($mark) !== $today) {
                // A reminder that could not be written must not keep anyone from the page. The next page tries again.
                rescue(function () use ($request, $mark, $today, $remind) {
                    $remind();
                    $request->session()->put($mark, $today);
                });
            }
        }

        return $next($request);
    }
}
