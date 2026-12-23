<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/** Turns away switched-off accounts and makes people replace a password they were handed. */
class KeepAccountValid
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ! $user->is_active) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('login');
        }
        if ($user?->must_change_password && ! $request->routeIs('password', 'password.save', 'logout')) {
            return redirect()->route('password');
        }

        return $next($request);
    }
}
