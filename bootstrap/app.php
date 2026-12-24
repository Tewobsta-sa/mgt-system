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
        $middleware->api(prepend: [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\LogCrudOperations::class,
            \App\Http\Middleware\SecurityHeaders::class,
        ]);

        $middleware->alias([
            'verified' => \App\Http\Middleware\EnsureEmailIsVerified::class,
            'require.init' => \App\Http\Middleware\RequireSystemInitialization::class,
        ]);

        //
    })
    // Shared hosting has no supervisor for a persistent worker — the
    // per-minute cron ticks schedule:run, which drains queued jobs
    // (mail) then exits. tries/backoff absorb transient shared-host
    // errors (e.g. MySQL "too many connections"); sleep=3 eases polling.
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        $schedule->command('queue:work database --stop-when-empty --max-time=55 --sleep=3 --tries=3 --backoff=10')
            ->everyMinute()
            // 10-minute mutex expiry: if a worker is killed mid-run, the
            // lock frees itself quickly instead of muting mail for a day.
            ->withoutOverlapping(10);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
