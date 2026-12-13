<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // Behind Render + Cloudflare the app only sees the internal port
        // (10000) unless it trusts the proxy headers — without this, /api/
        // redirects to http://fidellink-api.onrender.com:10000/api.
        $middleware->trustProxies(at: '*');

        $middleware->api(prepend: [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
        ]);

        $middleware->throttleApi('120,1');

        // API guests get a JSON 401, not a redirect to a web login page
        // (there is no 'login' route, so the default redirect 500s).
        $middleware->redirectGuestsTo(fn ($request) => $request->is('api/*') ? null : route('login'));

        $middleware->alias([
            'active.user' => \App\Http\Middleware\EnsureUserIsActive::class,
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Always return clean JSON for API errors instead of HTML/stack traces
        $exceptions->shouldRenderJsonWhen(function ($request, \Throwable $e) {
            return $request->is('api/*') || $request->expectsJson();
        });
    })
    ->withProviders([
        // Registers the Brevo HTTPS mail transport (Mail::extend('brevo')).
        \App\Providers\AppServiceProvider::class,
    ])->create();
