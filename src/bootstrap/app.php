<?php

use App\Http\Middleware\SetUserClock;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: env('TRUSTED_PROXIES', ''));
        // Appended, so the session has started and the user can be read.
        $middleware->web(append: [SetUserClock::class]);
        // Mail providers POST one-click unsubscribes (RFC 8058) without cookies,
        // so there's no token to send. The route checks a signature instead.
        $middleware->preventRequestForgery(except: ['unsubscribe/*']);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('app:check-new-episodes')->dailyAt('06:00')->withoutOverlapping();
        $schedule->command('app:check-movie-releases')->dailyAt('06:00')->withoutOverlapping();

        // Hourly, because each user is alerted from 8am in their own time zone.
        $schedule->command('app:send-alerts')->hourly()->withoutOverlapping();
        $schedule->command('app:prune-unverified-users')->dailyAt('05:00')->withoutOverlapping();

        $heartbeat = $schedule->command('app:send-heartbeat');
        if (strtolower((string) config('services.heartbeat.frequency')) === 'monthly') {
            $heartbeat->monthlyOn(1, '06:00');
        } else {
            $heartbeat->weeklyOn(1, '06:00');
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
