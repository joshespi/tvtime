<?php

use App\Http\Controllers\CalendarController;
use App\Http\Controllers\CatalogController;
use App\Http\Controllers\HistoryController;
use App\Http\Controllers\MovieController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\RecommendationController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\ShowController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\UnsubscribeController;
use App\Http\Controllers\UpNextController;
use App\Http\Controllers\WatchStatusController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome');

// Static per deploy, so it skips the session (no DB session write per fetch)
// and lets the browser cache it for a day.
Route::get('/manifest.webmanifest', function () {
    return response()->view('manifest')
        ->header('Content-Type', 'application/manifest+json')
        ->header('Cache-Control', 'public, max-age=86400');
})->name('manifest')->withoutMiddleware('web');

// Reached from alert emails, so no sign-in: the signature is what protects them.
// Signed on the path only, so a proxy that changes the scheme or host can't
// break links already sitting in inboxes. The POST is also exempt from CSRF
// (bootstrap/app.php) for mail providers' one-click unsubscribe.
Route::middleware('signed:relative')->group(function () {
    Route::get('/unsubscribe/{user}', [UnsubscribeController::class, 'show'])->name('unsubscribe.show');
    Route::post('/unsubscribe/{user}', [UnsubscribeController::class, 'store'])->name('unsubscribe.store');
});

// Open without a confirmed email, so someone who mistyped their address can fix
// it or leave. Everything else signed-in belongs in the `verified` group below.
Route::middleware('auth')->group(function () {
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])
        ->middleware('throttle:confirmation-email')
        ->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', UpNextController::class)->middleware('throttle:title-search')->name('dashboard');
    Route::get('/airing-soon', [UpNextController::class, 'airingSoon'])->name('airing-soon.index');

    Route::get('/search/suggest', [SearchController::class, 'suggest'])
        ->middleware('throttle:30,1')
        ->name('search.suggest');
    Route::post('/search', [SearchController::class, 'store'])
        ->middleware('throttle:add-title')
        ->name('search.store');

    // {type} binds to App\Support\MediaType, so an unknown type 404s.
    Route::get('/catalog/{type}/{tmdbId}', [CatalogController::class, 'show'])
        ->whereNumber('tmdbId')
        ->middleware('throttle:catalog')
        ->name('catalog.show');

    Route::post('/recommendations/dismiss', [RecommendationController::class, 'dismiss'])->name('recommendations.dismiss');

    Route::get('/shows', [ShowController::class, 'index'])->middleware('throttle:title-search')->name('shows.index');
    Route::get('/shows/{show}', [ShowController::class, 'show'])->name('shows.show');
    Route::patch('/shows/{userShow}/status', [ShowController::class, 'updateStatus'])->name('shows.update-status');
    Route::patch('/shows/{userShow}/rating', [ShowController::class, 'updateRating'])->name('shows.update-rating');
    Route::delete('/shows/{userShow}', [ShowController::class, 'destroy'])->name('shows.destroy');

    Route::post('/episodes/{episode}/toggle-watched', [WatchStatusController::class, 'toggle'])->name('episodes.toggle-watched');
    Route::post('/episodes/{episode}/mark-through', [WatchStatusController::class, 'markThrough'])->name('episodes.mark-through');
    Route::patch('/episodes/{episode}/watched-date', [WatchStatusController::class, 'updateDate'])->name('episodes.update-watched-date');
    Route::post('/shows/{show}/seasons/{season}/mark-watched', [WatchStatusController::class, 'markSeason'])
        ->whereNumber('season')
        ->name('seasons.mark-watched');

    Route::get('/movies', [MovieController::class, 'index'])->middleware('throttle:title-search')->name('movies.index');
    Route::post('/movies/{userMovie}/toggle-watched', [MovieController::class, 'toggleWatched'])->name('movies.toggle-watched');
    Route::post('/movies/{userMovie}/watch-again', [MovieController::class, 'watchAgain'])->name('movies.watch-again');
    Route::patch('/movies/{userMovie}/rating', [MovieController::class, 'updateRating'])->name('movies.update-rating');
    Route::delete('/movies/{userMovie}', [MovieController::class, 'destroy'])->name('movies.destroy');
    Route::patch('/movie-watches/{movieWatch}', [MovieController::class, 'updateWatch'])->name('movie-watches.update');
    Route::delete('/movie-watches/{movieWatch}', [MovieController::class, 'destroyWatch'])->name('movie-watches.destroy');

    Route::get('/history', HistoryController::class)->name('history.index');
    Route::get('/history/export', [HistoryController::class, 'export'])->name('history.export');

    Route::get('/calendar', CalendarController::class)->name('calendar.index');

    Route::post('/push-subscriptions', [PushSubscriptionController::class, 'store'])->name('push-subscriptions.store');
    Route::delete('/push-subscriptions', [PushSubscriptionController::class, 'destroy'])->name('push-subscriptions.destroy');

    Route::patch('/profile/recommendations', [ProfileController::class, 'updateRecommendations'])->name('profile.recommendations');
    Route::patch('/profile/notifications', [ProfileController::class, 'updateNotifications'])->name('profile.notifications');
    Route::get('/profile/stats', StatsController::class)->name('profile.stats');

    Route::get('/donate', fn () => view('donate', ['btcAddress' => config('donate.btc_address')]))->name('donate');
});

require __DIR__.'/auth.php';
