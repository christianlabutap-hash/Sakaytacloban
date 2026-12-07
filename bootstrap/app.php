<?php

/*
 * Application bootstrap (Laravel 12 style).
 *
 * Wires the web/console routes, registers the two admin middleware aliases,
 * and exempts the read-only planner API from CSRF checks because it stores
 * nothing about the commuter.
 */

use App\Http\Middleware\AuthenticateAdmin;
use App\Http\Middleware\EnsureAdminRole;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'admin.auth' => AuthenticateAdmin::class,
            'admin.role' => EnsureAdminRole::class,
        ]);

        // The public planner API only reads reference data and stores nothing
        // about the commuter, so it is not a CSRF-sensitive endpoint.
        $middleware->validateCsrfTokens(except: [
            'api/journeys',
            'api/landmarks',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
