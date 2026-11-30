<?php

use App\Http\Middleware\Authenticate;
use App\Http\Middleware\EnsureRoleIsNot;
use App\Http\Middleware\EnsureUserHasCommunity;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\HandleCors;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend([
            HandleCors::class,
        ]);
        $middleware->append(SecurityHeaders::class);
        $middleware->alias([
            'auth' => Authenticate::class,
            'role' => EnsureUserHasRole::class,
            'role_not' => EnsureRoleIsNot::class,
            'community' => EnsureUserHasCommunity::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->reportable(function (Throwable $e) {
            if (str_contains($e->getMessage(), 'stty')) {
                return false;
            }
        });
    })->create();
