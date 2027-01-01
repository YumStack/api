<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'driver.token' => \App\Http\Middleware\EnsureDriverToken::class,
            'staff.access' => \App\Http\Middleware\EnsureStaffAccess::class,
        ]);
        $middleware->web(append: [
            \App\Http\Middleware\EnsureBuildAssetsAvailable::class,
            \App\Http\Middleware\AddSecurityHeaders::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\AddSecurityHeaders::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
