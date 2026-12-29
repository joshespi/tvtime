<?php

namespace App\Providers;

use App\Models\UserMovie;
use App\Models\UserShow;
use App\Policies\OwnedByUserPolicy;
use App\Services\Shows\TmdbClient;
use App\Support\UserClock;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // One instance per request/command run, not one per injection — lets
        // TmdbClient::$imdbIdCache actually dedupe cast lookups across every
        // service that resolves it in the same run (e.g. both ShowSyncService
        // and MovieSyncService in one request). Safe as a
        // singleton because this app runs on php-fpm, not Octane — nothing
        // persists across requests.
        $this->app->singleton(TmdbClient::class);

        // Scoped rather than singleton: a queue worker lives across jobs, and
        // one job's user must not carry over into the next.
        $this->app->scoped(UserClock::class);
    }

    public function boot(): void
    {
        Gate::policy(UserShow::class, OwnedByUserPolicy::class);
        Gate::policy(UserMovie::class, OwnedByUserPolicy::class);

        $this->defineRateLimits();
    }

    /**
     * Used by the routes as throttle:<name>. All are well above what a person
     * does by hand; they stop scripts from flooding our mail account or TMDB.
     */
    private function defineRateLimits(): void
    {
        // Every attempt, valid or not. The 5 accounts an hour rule is in
        // RegisteredUserController, where it can skip failed validation.
        RateLimiter::for('register', fn (Request $request) => Limit::perHour(30)->by($request->ip()));

        // Keyed by route too, so asking for links doesn't use up the tries at
        // setting the new password.
        RateLimiter::for('password-reset', fn (Request $request) => Limit::perHour(10)
            ->by($request->route()->getName().'|'.$request->ip()));

        // Shared by the resend button and the profile form, since changing the
        // address sends the same email. Other profile edits aren't counted.
        RateLimiter::for('confirmation-email', fn (Request $request) => $request->routeIs('profile.update')
            && $request->input('email') === $request->user()->email
                ? Limit::none()
                : Limit::perHour(10)->by($request->user()->id));

        RateLimiter::for('add-title', fn (Request $request) => Limit::perMinute(30)->by($request->user()->id));

        RateLimiter::for('catalog', fn (Request $request) => Limit::perMinute(60)->by($request->user()->id));

        // The dashboard and list pages only ask TMDB when they carry a search.
        RateLimiter::for('title-search', fn (Request $request) => $request->filled('q')
            ? Limit::perMinute(30)->by($request->user()->id)
            : Limit::none());
    }
}
