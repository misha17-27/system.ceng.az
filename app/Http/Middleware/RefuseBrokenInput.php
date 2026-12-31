<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Turns away what no form of this site sends: a list in place of a text, a text in place of a list, and text that PostgreSQL cannot keep. */
class RefuseBrokenInput
{
    /** The fields that hold a list, and how deep it goes. */
    private const LISTS = ['lines' => 2, 'rows' => 1, 'units' => 1, 'reasons' => 1, 'roles' => 1, 'projects' => 1, 'photos' => 1, 'files' => 1, 'shown' => 1, 'ticked' => 1, 'sections' => 1, 'people' => 1, 'agreed' => 1, 'links' => 1, 'works' => 2, 'kept' => 2];

    public function handle(Request $request, Closure $next): Response
    {
        foreach ($request->input() as $name => $value) {
            abort_unless($this->isSound($name, 0) && $this->isSound($value, self::LISTS[$name] ?? 0), 400);
        }

        return $next($request);
    }

    private function isSound(mixed $value, int $depth): bool
    {
        if ($depth > 0) {
            return is_array($value) && collect($value)->every(fn (mixed $item, int|string $key) => $this->isSound($key, 0) && $this->isSound($item, $depth - 1));
        }

        return ! is_array($value) && (! is_string($value) || (! str_contains($value, "\0") && mb_check_encoding($value, 'UTF-8')));
    }
}
