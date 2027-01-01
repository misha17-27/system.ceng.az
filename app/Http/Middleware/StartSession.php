<?php

namespace App\Http\Middleware;

use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession as Base;
use Symfony\Component\HttpFoundation\Response;

/**
 * A photo only asks the session who has signed in, and does not write it. An album loads twenty of them at once: each would write the session as it was
 * when the photo was asked for. That is work for nothing, it brings back a session that was closed meanwhile, and the message about what has just been done gets lost.
 */
class StartSession extends Base
{
    /** The pictures of an instruction come the same way. Whoever opens a link to a file without having signed in is still brought back to it afterwards, so for them the session is written. */
    public static function onlyReads(Request $request): bool
    {
        return $request->isMethod('GET') && ($request->routeIs('files.tile', 'guide.picture') || $request->routeIs('files.show', 'guide.pdf') && $request->user() !== null);
    }

    protected function storeCurrentUrl(Request $request, $session): void
    {
        if (! self::onlyReads($request)) {
            parent::storeCurrentUrl($request, $session);
        }
    }

    protected function addCookieToResponse(Response $response, Session $session): void
    {
        if (! self::onlyReads(request())) {
            parent::addCookieToResponse($response, $session);
        }
    }

    protected function saveSession($request): void
    {
        if (! self::onlyReads($request)) {
            parent::saveSession($request);
        }
    }
}
