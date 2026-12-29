<?php

namespace Tests\Feature\Console;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\NotificationSent;
use App\Models\Show;
use App\Models\User;
use App\Models\UserMovie;
use App\Models\WatchStatus;
use App\Notifications\Alert;
use App\Notifications\DailyAlertEmail;
use App\Notifications\TitleAlertPush;
use App\Support\TrackingStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SendAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A Tuesday, an hour after alerts start for a user in UTC.
        $this->travelTo('2026-03-10 09:00:00');
    }

    public function test_alerts_about_an_episode_airing_today(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $episode = $this->episodeFor($user, '2026-03-10');

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$episode]]);
        $this->assertAlerted($user, TitleAlertPush::class, [[$episode]]);
    }

    public function test_alerts_about_a_watchlisted_movie_releasing_today(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $movie = $this->movieFor($user, '2026-03-10');

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$movie]]);
        $this->assertAlerted($user, TitleAlertPush::class, [[$movie]]);
    }

    public function test_each_user_is_alerted_from_8am_in_their_own_time_zone(): void
    {
        Notification::fake();
        $berlin = $this->subscriber(['timezone' => 'Europe/Berlin']);
        $denver = $this->subscriber(['timezone' => 'America/Denver']);
        $this->episodeFor($berlin, '2026-03-10');
        $this->episodeFor($denver, '2026-03-10');

        $this->travelTo('2026-03-10 06:59:00'); // 07:59 in Berlin
        $this->sendAlerts();
        Notification::assertNothingSent();

        $this->travelTo('2026-03-10 07:00:00'); // 08:00 in Berlin, 01:00 in Denver
        $this->sendAlerts();
        Notification::assertSentToTimes($berlin, DailyAlertEmail::class, 1);
        Notification::assertNothingSentTo($denver);

        $this->travelTo('2026-03-10 14:00:00'); // 08:00 in Denver
        $this->sendAlerts();
        Notification::assertSentToTimes($berlin, DailyAlertEmail::class, 1);
        Notification::assertSentToTimes($denver, DailyAlertEmail::class, 1);
    }

    public function test_today_is_the_users_own_date(): void
    {
        Notification::fake();
        // 20:00 on the 9th in Denver, 11:00 on the 10th in Tokyo.
        $this->travelTo('2026-03-10 02:00:00');
        $denver = $this->subscriber(['timezone' => 'America/Denver']);
        $tokyo = $this->subscriber(['timezone' => 'Asia/Tokyo']);
        $this->episodeFor($denver, '2026-03-10');
        $episode = $this->episodeFor($tokyo, '2026-03-10');

        $this->sendAlerts();

        Notification::assertNothingSentTo($denver);
        $this->assertAlerted($tokyo, DailyAlertEmail::class, [[$episode]]);
        $this->assertSame('2026-03-09', $denver->fresh()->last_alerted_on->toDateString());
        $this->assertSame('2026-03-10', $tokyo->fresh()->last_alerted_on->toDateString());
    }

    public function test_a_ten_episode_drop_is_one_email_and_one_push(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $show = $this->showFor($user);
        $episodes = Episode::factory()->count(10)
            ->sequence(fn ($sequence) => ['episode_number' => $sequence->index + 1])
            ->create(['show_id' => $show->id, 'air_date' => '2026-03-10']);

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [$episodes->all()]);
        $this->assertAlerted($user, TitleAlertPush::class, [$episodes->all()]);
    }

    public function test_several_titles_share_an_email_but_get_a_push_each(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $first = $this->episodeFor($user, '2026-03-09');
        $second = $this->episodeFor($user, '2026-03-10');
        $movie = $this->movieFor($user, '2026-03-10');

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$first, $second, $movie]]);
        $this->assertAlerted($user, TitleAlertPush::class, [[$first], [$second], [$movie]]);
    }

    public function test_a_second_run_the_same_day_sends_nothing(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $this->episodeFor($user, '2026-03-10');

        $this->sendAlerts();
        $this->travel(1)->hours();
        $this->sendAlerts();

        Notification::assertSentToTimes($user, DailyAlertEmail::class, 1);
        Notification::assertSentToTimes($user, TitleAlertPush::class, 1);
    }

    /**
     * Under SQLite the column holds whatever text was written: a plain date from
     * the claim, or a date with a midnight time from the model's cast.
     *
     * @return array<string, array{string, bool}>
     */
    public static function claims(): array
    {
        return [
            'today' => ['2026-03-10', false],
            'today, as the cast writes it' => ['2026-03-10 00:00:00', false],
            'yesterday' => ['2026-03-09', true],
            'yesterday, as the cast writes it' => ['2026-03-09 00:00:00', true],
        ];
    }

    #[DataProvider('claims')]
    public function test_the_claim_compares_whole_days(string $stored, bool $isDue): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $this->episodeFor($user, '2026-03-10');
        DB::table('users')->update(['last_alerted_on' => $stored]);

        $this->sendAlerts();

        Notification::assertSentToTimes($user, DailyAlertEmail::class, $isDue ? 1 : 0);
    }

    public function test_a_user_claimed_by_another_run_after_being_loaded_is_left_alone(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $this->episodeFor($user, '2026-03-10');
        User::retrieved(fn () => DB::table('users')->update(['last_alerted_on' => '2026-03-10']));

        $this->sendAlerts();

        Notification::assertNothingSent();
    }

    public function test_a_missed_day_is_made_up_for(): void
    {
        Notification::fake();
        $user = $this->subscriber(['last_alerted_on' => '2026-03-08']);
        $missed = $this->episodeFor($user, '2026-03-09');
        $today = $this->episodeFor($user, '2026-03-10');

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$missed, $today]]);
    }

    public function test_the_window_is_today_and_the_two_days_before(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $this->episodeFor($user, '2026-03-07');
        $oldestEpisode = $this->episodeFor($user, '2026-03-08');
        $this->episodeFor($user, '2026-03-11');
        $this->movieFor($user, '2026-03-07');
        $oldestMovie = $this->movieFor($user, '2026-03-08');
        $this->movieFor($user, '2026-03-11');

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$oldestEpisode, $oldestMovie]]);
    }

    public function test_nothing_from_before_the_day_a_title_was_added(): void
    {
        Notification::fake();
        // Added at 22:00 on the 9th in Denver, which is already the 10th in UTC.
        $added = ['created_at' => '2026-03-10 04:00:00'];
        $this->travelTo('2026-03-10 15:00:00');
        $user = $this->subscriber(['timezone' => 'America/Denver']);
        $show = Show::factory()->create();
        $this->trackShow($user, $show, $added);
        Episode::factory()->create(['show_id' => $show->id, 'air_date' => '2026-03-08']);
        $sameDay = Episode::factory()->create(['show_id' => $show->id, 'air_date' => '2026-03-09']);
        $this->trackMovie($user, Movie::factory()->create(['release_date' => '2026-03-08']), $added);
        $sameDayMovie = Movie::factory()->create(['release_date' => '2026-03-09']);
        $this->trackMovie($user, $sameDayMovie, $added);

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$sameDay, $sameDayMovie]]);
    }

    public function test_watched_items_are_left_out(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $episode = $this->episodeFor($user, '2026-03-10');
        WatchStatus::markWatched($user->id, [$episode->id]);
        $movie = Movie::factory()->create(['release_date' => '2026-03-10']);
        UserMovie::factory()->watched()->create(['user_id' => $user->id, 'movie_id' => $movie->id, 'created_at' => '2026-01-01']);

        $this->sendAlerts();

        Notification::assertNothingSent();
    }

    public function test_paused_and_dropped_shows_are_left_out(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $this->episodeFor($user, '2026-03-10', TrackingStatus::Paused);
        $this->episodeFor($user, '2026-03-10', TrackingStatus::Dropped);

        $this->sendAlerts();

        Notification::assertNothingSent();
    }

    public function test_items_already_sent_on_any_channel_are_left_out(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $this->markSent($user, $this->episodeFor($user, '2026-03-10'), 'push');
        $this->markSent($user, $this->movieFor($user, '2026-03-10'), 'mail');

        $this->sendAlerts();

        Notification::assertNothingSent();
    }

    public function test_what_was_sent_is_matched_by_user_and_by_kind_of_item(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $episode = $this->episodeFor($user, '2026-03-10');
        $this->markSent(User::factory()->unverified()->create(), $episode, 'mail');
        // The same id, but a movie's.
        NotificationSent::factory()->create([
            'user_id' => $user->id, 'subject_type' => Movie::class, 'subject_id' => $episode->id,
        ]);

        $this->sendAlerts();

        $this->assertAlerted($user, DailyAlertEmail::class, [[$episode]]);
    }

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function channels(): array
    {
        return [
            'email off' => [false, true],
            'push off' => [true, false],
            'both off' => [false, false],
        ];
    }

    #[DataProvider('channels')]
    public function test_a_channel_that_is_off_gets_nothing(bool $email, bool $push): void
    {
        Notification::fake();
        $user = $this->subscriber(['email_alerts_enabled' => $email, 'push_alerts_enabled' => $push]);
        $this->episodeFor($user, '2026-03-10');

        $this->sendAlerts();

        Notification::assertSentToTimes($user, DailyAlertEmail::class, $email ? 1 : 0);
        Notification::assertSentToTimes($user, TitleAlertPush::class, $push ? 1 : 0);
    }

    public function test_an_unconfirmed_user_gets_nothing(): void
    {
        Notification::fake();
        $user = $this->subscriber(['email_verified_at' => null]);
        $this->episodeFor($user, '2026-03-10');

        $this->sendAlerts();

        Notification::assertNothingSent();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function recipients(): array
    {
        return [
            'alerted' => [[]],
            'both channels off' => [['email_alerts_enabled' => false, 'push_alerts_enabled' => false]],
            'unconfirmed' => [['email_verified_at' => null]],
        ];
    }

    #[DataProvider('recipients')]
    public function test_a_finished_show_with_a_new_episode_goes_back_to_watching(array $attributes): void
    {
        Notification::fake();
        $user = $this->subscriber($attributes);
        $this->episodeFor($user, '2026-03-10', TrackingStatus::Finished);

        $this->sendAlerts();

        $this->assertSame(TrackingStatus::Watching, $user->shows()->sole()->status);
        Notification::assertSentToTimes($user, DailyAlertEmail::class, $attributes === [] ? 1 : 0);
    }

    public function test_finished_status_is_only_rechecked_for_shows_with_an_episode_in_the_window(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        // Unwatched, but too long ago — the run leaves the status be.
        $this->episodeFor($user, '2026-03-07', TrackingStatus::Finished);

        $this->sendAlerts();

        $this->assertSame(TrackingStatus::Finished, $user->shows()->sole()->status);
    }

    public function test_a_delivered_email_records_every_item(): void
    {
        $user = User::factory()->create();
        $episode = $this->episodeFor($user, '2026-03-10');
        $movie = $this->movieFor($user, '2026-03-10');

        $this->sendAlerts();

        $this->assertCount(1, $this->mailbox());
        $this->assertDatabaseCount('notifications_sent', 2);
        $this->assertDatabaseHas('notifications_sent', ['user_id' => $user->id, 'subject_type' => Episode::class, 'subject_id' => $episode->id, 'channel' => 'mail']);
        $this->assertDatabaseHas('notifications_sent', ['user_id' => $user->id, 'subject_type' => Movie::class, 'subject_id' => $movie->id, 'channel' => 'mail']);

        $this->travelTo('2026-03-11 09:00:00');
        $this->sendAlerts();

        $this->assertCount(1, $this->mailbox());
    }

    public function test_a_failed_send_is_tried_again_the_next_morning_and_not_before(): void
    {
        $user = User::factory()->create();
        $this->episodeFor($user, '2026-03-10');
        $mailIsDown = true;
        Event::listen(MessageSending::class, function () use (&$mailIsDown) {
            throw_if($mailIsDown, new RuntimeException('Mail is down'));
        });

        $this->sendAlerts();
        $this->assertDatabaseCount('notifications_sent', 0);

        $mailIsDown = false;
        $this->travelTo('2026-03-10 10:00:00');
        $this->sendAlerts();
        $this->assertCount(0, $this->mailbox());

        $this->travelTo('2026-03-11 08:00:00');
        $this->sendAlerts();
        $this->assertStringContainsString('aired yesterday', $this->mailbox()->sole()->getOriginalMessage()->getTextBody());
        $this->assertDatabaseCount('notifications_sent', 1);
    }

    public function test_one_users_failure_does_not_stop_the_others(): void
    {
        $broken = User::factory()->create(['timezone' => 'Not/AZone']);
        $user = User::factory()->create();
        $this->episodeFor($broken, '2026-03-10');
        $this->episodeFor($user, '2026-03-10');

        $this->sendAlerts();

        $this->assertSame($user->email, $this->mailbox()->sole()->getOriginalMessage()->getTo()[0]->getAddress());
    }

    public function test_a_dry_run_lists_what_a_real_run_sends_and_leaves_no_trace(): void
    {
        Notification::fake();
        $user = $this->subscriber();
        $episode = $this->episodeFor($user, '2026-03-10', TrackingStatus::Finished);
        $movie = $this->movieFor($user, '2026-03-09');
        $before = $this->databaseContents();

        Artisan::call('app:send-alerts', ['--dry-run' => true]);
        $output = Artisan::output();

        $this->assertStringContainsString("User {$user->id}: email", $output);
        $this->assertStringContainsString("User {$user->id}: push", $output);
        $this->assertStringContainsString("{$episode->show->title} {$episode->label()} (2026-03-10)", $output);
        $this->assertStringContainsString("{$movie->title} (2026-03-09)", $output);
        $this->assertStringContainsString('would queue 3 alert(s)', $output);
        $this->assertStringNotContainsString($user->email, $output);
        Notification::assertNothingSent();
        $this->assertEquals($before, $this->databaseContents());

        $this->artisan('app:send-alerts')->expectsOutputToContain('Queued 3 alert(s)')->assertSuccessful();
        $this->assertAlerted($user, DailyAlertEmail::class, [[$episode, $movie]]);

        // Already handled today, so a dry run now has nothing to list.
        $this->artisan('app:send-alerts --dry-run')->expectsOutputToContain('would queue 0 alert(s)')->assertSuccessful();
    }

    private function sendAlerts(): void
    {
        $this->artisan('app:send-alerts')->assertSuccessful();
    }

    /** A user with both channels available. */
    private function subscriber(array $attributes = []): User
    {
        $user = User::factory()->create();
        // forceFill, as last_alerted_on isn't fillable.
        $user->forceFill($attributes)->save();
        $user->updatePushSubscription("https://push.example.com/{$user->id}", 'key', 'token');

        return $user;
    }

    /** A show the user has tracked since long before any date used here. */
    private function showFor(User $user, TrackingStatus $status = TrackingStatus::Watching): Show
    {
        $show = Show::factory()->create();
        $this->trackShow($user, $show, ['status' => $status, 'created_at' => '2026-01-01']);

        return $show;
    }

    private function episodeFor(User $user, string $airDate, TrackingStatus $status = TrackingStatus::Watching): Episode
    {
        return Episode::factory()->create(['show_id' => $this->showFor($user, $status)->id, 'air_date' => $airDate]);
    }

    private function movieFor(User $user, string $releaseDate): Movie
    {
        $movie = Movie::factory()->create(['release_date' => $releaseDate]);
        $this->trackMovie($user, $movie, ['created_at' => '2026-01-01']);

        return $movie;
    }

    private function markSent(User $user, Episode|Movie $item, string $channel): void
    {
        NotificationSent::factory()->create([
            'user_id' => $user->id,
            'subject_type' => $item->getMorphClass(),
            'subject_id' => $item->id,
            'channel' => $channel,
        ]);
    }

    /**
     * Asserts the user got exactly these alerts, given as the items in each.
     *
     * @param  class-string<Alert>  $class
     * @param  array<int, array<int, Model>>  $expected
     */
    private function assertAlerted(User $user, string $class, array $expected): void
    {
        $key = fn (Model $item) => class_basename($item)." {$item->getKey()}";

        $this->assertSame(
            array_map(fn (array $items) => array_map($key, $items), $expected),
            Notification::sent($user, $class)->map(fn (Alert $alert) => array_map($key, $alert->subjects()))->all(),
        );
    }

    private function mailbox()
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }

    /** @return array<string, mixed> */
    private function databaseContents(): array
    {
        return collect(['users', 'user_shows', 'user_movies', 'watch_status', 'notifications_sent', 'jobs'])
            ->mapWithKeys(fn (string $table) => [$table => DB::table($table)->get()->all()])
            ->all();
    }
}
