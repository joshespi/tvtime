<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Show;
use App\Models\User;
use App\Models\UserMovie;
use App\Models\WatchStatus;
use App\Support\TrackingStatus;
use App\Support\UserClock;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Each zone is tested at an hour, and on a month boundary, where its date differs from UTC's. */
class UserTimezoneTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{0: string, 1: string, 2: string}> zone, UTC time, the date there */
    public static function zones(): array
    {
        return [
            'behind UTC' => ['America/Denver', '2026-02-01 02:00:00', '2026-01-31'],
            'ahead of UTC' => ['Pacific/Auckland', '2026-01-31 13:00:00', '2026-02-01'],
        ];
    }

    #[DataProvider('zones')]
    public function test_an_episode_dated_tomorrow_is_upcoming_and_todays_has_aired(string $zone, string $utc, string $today): void
    {
        $this->travelTo($utc);
        $user = User::factory()->create(['timezone' => $zone]);
        $show = Show::factory()->create();
        $this->trackShow($user, $show);
        $airsToday = Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 1, 'air_date' => $today]);
        $airsTomorrow = Episode::factory()->create(['show_id' => $show->id, 'season' => 1, 'episode_number' => 2, 'air_date' => Carbon::parse($today)->addDay()]);

        $response = $this->actingAs($user)->get('/dashboard')->assertOk()->assertSee('Tomorrow');

        $this->assertSame([$airsToday->id], $response->viewData('upNext')->pluck('episode.id')->all());
        $this->assertSame([$airsTomorrow->id], $response->viewData('airingSoon')->pluck('episode.id')->all());
        $this->assertTrue($airsToday->hasAired());
        $this->assertTrue($airsTomorrow->isUpcoming());
    }

    #[DataProvider('zones')]
    public function test_the_calendar_opens_on_and_highlights_the_local_day(string $zone, string $utc, string $today): void
    {
        $this->travelTo($utc);
        $user = User::factory()->create(['timezone' => $zone]);

        $response = $this->actingAs($user)->get('/calendar')->assertOk();

        $highlighted = $response->viewData('weeks')->flatten(1)->where('isToday', true);
        $this->assertSame([$today], $highlighted->map(fn ($day) => $day['date']->toDateString())->values()->all());
        $this->assertSame(substr($today, 0, 7), $response->viewData('month')->format('Y-m'));
        $this->assertTrue($response->viewData('isCurrentMonth'));
    }

    #[DataProvider('zones')]
    public function test_history_export_and_movie_cards_show_the_local_watch_date(string $zone, string $utc, string $today): void
    {
        $this->travelTo($utc);
        $user = User::factory()->create(['timezone' => $zone]);
        UserMovie::factory()->watched()->create(['user_id' => $user->id]);
        $localDate = Carbon::parse($today)->format('M j, Y');

        $this->actingAs($user)->get('/history')->assertSee("Watched {$localDate}");
        $this->actingAs($user)->get('/movies')->assertSee("last on {$localDate}");

        $export = $this->actingAs($user)->get('/history/export');
        $export->assertDownload("watch-history-{$today}.csv");
        $this->assertStringContainsString(Carbon::parse($utc)->setTimezone($zone)->format('Y-m-d H:i:s'), $export->streamedContent());
    }

    /** Both watches fall on Jan 31 in UTC, but on two consecutive local days. */
    #[DataProvider('streakWatches')]
    public function test_streaks_group_by_the_local_day(string $zone, array $watchedAt): void
    {
        $this->travelTo('2026-02-01 02:00:00');
        $user = User::factory()->create(['timezone' => $zone]);

        foreach ($watchedAt as $at) {
            WatchStatus::factory()->create(['user_id' => $user->id, 'watched_at' => $at]);
        }

        $this->assertSame(2, $this->actingAs($user)->get('/profile/stats')->viewData('longestStreak'));
    }

    /** @return array<string, array{0: string, 1: list<string>}> */
    public static function streakWatches(): array
    {
        return [
            'behind UTC' => ['America/Denver', ['2026-01-31 05:00:00', '2026-01-31 20:00:00']],
            'ahead of UTC' => ['Pacific/Auckland', ['2026-01-31 05:00:00', '2026-01-31 13:00:00']],
        ];
    }

    public function test_this_year_starts_at_the_users_new_year(): void
    {
        $this->travelTo('2026-06-01 12:00:00');
        $user = User::factory()->create(['timezone' => 'America/Denver']);
        // 7pm on Dec 31, then 1am on Jan 1, in Denver.
        WatchStatus::factory()->create(['user_id' => $user->id, 'watched_at' => '2026-01-01 02:00:00']);
        WatchStatus::factory()->create(['user_id' => $user->id, 'watched_at' => '2026-01-01 08:00:00']);

        $response = $this->actingAs($user)->get('/profile/stats');

        $this->assertSame(2, $response->viewData('episodesWatchedTotal'));
        $this->assertSame(1, $response->viewData('episodesWatchedThisYear'));
    }

    /** The console commands run this for many users with nobody signed in. */
    public function test_finished_status_uses_each_owners_day(): void
    {
        $this->travelTo('2026-02-01 02:00:00');
        $show = Show::factory()->create();
        $watched = Episode::factory()->create(['show_id' => $show->id, 'air_date' => '2026-01-20']);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => '2026-02-01']);

        $statuses = collect(['America/Denver', 'Pacific/Auckland'])->mapWithKeys(function (string $zone) use ($show, $watched) {
            $user = User::factory()->create(['timezone' => $zone]);
            WatchStatus::factory()->watched()->create(['user_id' => $user->id, 'episode_id' => $watched->id]);
            $userShow = $this->trackShow($user, $show, ['status' => TrackingStatus::Finished]);
            $userShow->refreshFinishedStatus();

            return [$zone => $userShow->fresh()->status];
        });

        $this->assertSame(TrackingStatus::Finished, $statuses['America/Denver']);
        $this->assertSame(TrackingStatus::Watching, $statuses['Pacific/Auckland']);
        $this->assertSame(config('app.schedule_timezone'), app(UserClock::class)->timezone());
    }

    #[DataProvider('zones')]
    public function test_the_countdown_badge_counts_from_the_users_day(string $zone, string $utc, string $localDate): void
    {
        $this->travelTo($utc);
        app(UserClock::class)->setUser(User::factory()->create(['timezone' => $zone]));
        $badge = fn (int $days): string => trim(strip_tags((string) $this->blade('<x-countdown :date="$date" />', [
            'date' => Carbon::parse($localDate)->addDays($days),
        ])));

        $this->assertSame('', $badge(-1));
        $this->assertSame('Today', $badge(0));
        $this->assertSame('Tomorrow', $badge(1));
        $this->assertSame('in 2 days', $badge(2));
    }

    public function test_the_migration_gives_existing_users_the_denver_zone(): void
    {
        $user = User::factory()->create();
        $migration = require database_path('migrations/2026_12_28_000000_add_timezone_to_users_table.php');

        $migration->down();
        $this->assertFalse(Schema::hasColumn('users', 'timezone'));
        $migration->up();

        $this->assertSame('America/Denver', $user->fresh()->timezone);
    }
}
