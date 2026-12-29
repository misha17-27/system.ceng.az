<?php

use App\Http\Middleware\CountLineBreaksOnce;
use App\Http\Middleware\KeepAccountValid;
use App\Http\Middleware\RefuseBrokenInput;
use App\Http\Middleware\RemindOfDates;
use App\Http\Middleware\StartSession;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        // Without a session: see the file.
        api: __DIR__.'/../routes/mcp.php',
        apiPrefix: '',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // A changed password signs the person out of every other device.
        $middleware->authenticateSessions();
        $middleware->web(replace: [\Illuminate\Session\Middleware\StartSession::class => StartSession::class]);
        $middleware->appendToGroup('web', [CountLineBreaksOnce::class, RefuseBrokenInput::class, KeepAccountValid::class, RemindOfDates::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
