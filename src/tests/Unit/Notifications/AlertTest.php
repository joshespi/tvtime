<?php

namespace Tests\Unit\Notifications;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\NotificationSent;
use App\Models\Show;
use App\Models\User;
use App\Notifications\DailyAlertEmail;
use App\Notifications\NewEpisodeAired;
use App\Notifications\TitleAlertPush;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Mail;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-03-10 14:00:00'); // Tuesday
    }

    public function test_an_email_about_one_episode_names_it_and_opens_the_show(): void
    {
        $episodes = $this->episodes(1);

        $mail = (new DailyAlertEmail($episodes))->toMail(User::factory()->create());

        $this->assertSame('New episode: Severance', $mail->subject);
        $this->assertSame(['"Severance" S2E1 — Part 1 is out today.'], array_map(strval(...), $mail->introLines));
        $this->assertSame(route('shows.show', $episodes[0]->show_id), $mail->actionUrl);
        $this->assertStringContainsString('Turn off email alerts', implode(' ', $mail->outroLines));
    }

    public function test_an_email_about_several_titles_counts_and_lists_them(): void
    {
        $movie = Movie::factory()->create(['title' => 'The Matrix', 'release_date' => '2026-03-09']);

        $mail = (new DailyAlertEmail($this->episodes(10), new Collection([$movie])))->toMail(User::factory()->create());

        $this->assertSame('10 new episodes: Severance, New movie: The Matrix', $mail->subject);
        $this->assertCount(11, $mail->introLines);
        $this->assertSame('"The Matrix" came out yesterday.', (string) $mail->introLines[10]);
        $this->assertSame(route('dashboard'), $mail->actionUrl);
    }

    public function test_a_title_with_markdown_characters_is_shown_as_it_is(): void
    {
        $title = 'M*A*S*H [x](https://example.com) _a_ `b` \\* <i> & Co';
        $movie = Movie::factory()->create(['title' => $title, 'release_date' => '2026-03-10']);
        $user = User::factory()->create();

        $user->notifyNow(new DailyAlertEmail(movies: new Collection([$movie])));

        $message = Mail::mailer('array')->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        preg_match('/<p[^>]*>("M.*?)<\/p>/s', $message->getHtmlBody(), $line);
        $this->assertSame("\"{$title}\" is out today.", html_entity_decode($line[1] ?? ''));
        $this->assertStringContainsString("\"{$title}\" is out today.", $message->getTextBody());
    }

    public function test_a_push_about_one_episode_names_it_and_opens_the_show(): void
    {
        $episodes = $this->episodes(1);

        $push = $this->push(new TitleAlertPush(episodes: $episodes));

        $this->assertSame('New episode: Severance', $push['title']);
        $this->assertSame('S2E1 — Part 1 is out today.', $push['body']);
        $this->assertSame('https://image.tmdb.org/t/p/w92/poster.jpg', $push['icon']);
        $this->assertSame(route('shows.show', $episodes[0]->show_id), $push['data']['url']);
        $this->assertSame("episode-{$episodes[0]->id}", $push['tag']);
    }

    public function test_a_push_about_several_episodes_counts_them(): void
    {
        $push = $this->push(new TitleAlertPush(episodes: $this->episodes(10)));

        $this->assertSame('10 new episodes: Severance', $push['title']);
        $this->assertSame('Latest: S2E10 — Part 10 is out today.', $push['body']);
    }

    public function test_a_push_about_a_movie_opens_the_movie_by_its_tmdb_id(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'title' => 'The Matrix', 'release_date' => '2026-03-10', 'poster_path' => null]);

        $push = $this->push(new TitleAlertPush(movies: new Collection([$movie])));

        $this->assertSame('New movie: The Matrix', $push['title']);
        $this->assertSame('"The Matrix" is out today.', $push['body']);
        $this->assertSame('/icon-192.png', $push['icon']);
        $this->assertSame(url('/catalog/movie/603'), $push['data']['url']);
        $this->assertSame("movie-{$movie->id}", $push['tag']);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function days(): array
    {
        return [
            'today' => ['UTC', '2026-03-10', 'is out today'],
            'yesterday' => ['UTC', '2026-03-09', 'aired yesterday'],
            'this week' => ['UTC', '2026-03-08', 'aired on Sunday'],
            'a week ago' => ['UTC', '2026-03-03', 'aired on Mar 3'],
            'today, where it is already the 11th' => ['Asia/Tokyo', '2026-03-11', 'is out today'],
            'yesterday, where it is already the 11th' => ['Asia/Tokyo', '2026-03-10', 'aired yesterday'],
        ];
    }

    #[DataProvider('days')]
    public function test_dates_are_worded_for_the_users_own_day_when_sent(string $timezone, string $airDate, string $expected): void
    {
        $this->travelTo('2026-03-10 16:00:00'); // 01:00 on the 11th in Tokyo
        $user = User::factory()->create(['timezone' => $timezone]);

        $mail = (new DailyAlertEmail($this->episodes(1, $airDate)))->toMail($user);

        $this->assertStringEndsWith(" {$expected}.", $mail->introLines[0]);
    }

    public function test_the_queued_job_carries_ids_and_survives_the_queue(): void
    {
        $alert = new DailyAlertEmail($this->episodes(2), Movie::factory()->count(1)->create(['title' => 'The Matrix']));

        $payload = serialize($alert);
        $restored = unserialize($payload);

        $this->assertStringNotContainsString('Severance', $payload);
        $this->assertStringNotContainsString('The Matrix', $payload);
        $this->assertCount(3, $restored->subjects());
        $this->assertTrue($restored->subjects()[0]->relationLoaded('show'));
    }

    public function test_mail_queued_before_an_unsubscribe_is_not_sent(): void
    {
        $user = User::factory()->create();
        $alert = new DailyAlertEmail($this->episodes(1));

        $this->assertTrue($alert->shouldSend($user, 'mail'));

        $user->update(['email_alerts_enabled' => false]);
        $this->assertFalse($alert->shouldSend($user, 'mail'));
    }

    public function test_nothing_is_sent_to_an_address_that_is_no_longer_confirmed(): void
    {
        $this->assertFalse((new DailyAlertEmail($this->episodes(1)))->shouldSend(User::factory()->unverified()->create(), 'mail'));
    }

    public function test_items_this_channel_already_delivered_are_dropped_at_send_time(): void
    {
        $user = User::factory()->create();
        $user->updatePushSubscription('https://push.example.com/1', 'key', 'token');
        [$first, $second] = $this->episodes(2);
        NotificationSent::factory()->create(['user_id' => $user->id, 'subject_id' => $first->id, 'channel' => 'mail']);

        $email = new DailyAlertEmail(new Collection([$first, $second]));
        $this->assertTrue($email->shouldSend($user, 'mail'));
        $this->assertSame([$second], $email->subjects());

        $this->assertFalse((new DailyAlertEmail(new Collection([$first])))->shouldSend($user, 'mail'));

        // The email arriving first must not swallow the push queued beside it.
        $push = new TitleAlertPush(episodes: new Collection([$first, $second]));
        $this->assertTrue($push->shouldSend($user, WebPushChannel::class));
        $this->assertCount(2, $push->subjects());
    }

    public function test_an_item_whose_date_moved_after_queueing_is_dropped(): void
    {
        $alert = new DailyAlertEmail($this->episodes(1, '2026-03-11'));

        $this->assertFalse($alert->shouldSend(User::factory()->create(), 'mail'));
    }

    public function test_a_job_queued_by_the_previous_release_still_runs_and_is_recorded(): void
    {
        $user = User::factory()->create();
        $episode = $this->episodes(1)[0];

        $job = unserialize(serialize(new SendQueuedNotifications($user, new NewEpisodeAired($episode), ['mail'])));
        $job->handle(app(ChannelManager::class));

        $this->assertCount(1, Mail::mailer('array')->getSymfonyTransport()->messages());
        $this->assertDatabaseHas('notifications_sent', ['user_id' => $user->id, 'subject_id' => $episode->id, 'channel' => 'mail']);
    }

    /** @return Collection<int, Episode> */
    private function episodes(int $count, string $airDate = '2026-03-10'): Collection
    {
        $show = Show::factory()->create(['title' => 'Severance', 'poster_path' => '/poster.jpg']);

        return Episode::factory()->count($count)
            ->sequence(fn ($sequence) => ['episode_number' => $sequence->index + 1, 'title' => 'Part '.($sequence->index + 1)])
            ->create(['show_id' => $show->id, 'season' => 2, 'air_date' => $airDate])
            ->load('show');
    }

    /** @return array<string, mixed> */
    private function push(TitleAlertPush $alert): array
    {
        return $alert->toWebPush(User::factory()->create(), $alert)->toArray();
    }
}
