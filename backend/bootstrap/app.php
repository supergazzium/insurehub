<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureTenant;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant' => EnsureTenant::class,
        ]);
        // Laravel 11 defaults redirectGuestsTo(route('login')), and the
        // Authenticate middleware follows that redirect whenever the request
        // doesn't send Accept: application/json — but this is a pure API with
        // no `login` route, so an unauthenticated browser/plain request blew up
        // as 500 "Route [login] not defined". Return null for api/* so the
        // middleware throws a plain AuthenticationException, which the handler
        // renders as 401 JSON (shouldRenderJsonWhen covers api/* below).
        $middleware->redirectGuestsTo(
            fn (Request $request) => $request->is('api/*') ? null : route('login'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );
    })->create();
