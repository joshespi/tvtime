<?php

namespace Tests\Feature;

use App\Models\Episode;
use App\Models\Movie;
use App\Models\User;
use App\Notifications\MovieReleased;
use App\Notifications\NewEpisodeAired;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use NotificationChannels\WebPush\PushSubscription;
use NotificationChannels\WebPush\WebPushChannel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AlertSettingsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, array{bool, bool}>
     */
    public static function settings(): array
    {
        return [
            'both on' => [true, true],
            'email only' => [true, false],
            'push only' => [false, true],
            'both off' => [false, false],
        ];
    }

    #[DataProvider('settings')]
    public function test_each_setting_is_saved_and_unchecking_turns_it_off(bool $email, bool $push): void
    {
        $user = User::factory()->create([
            'email_alerts_enabled' => ! $email,
            'push_alerts_enabled' => ! $push,
        ]);

        // An unchecked box is left out of the request entirely.
        $this->actingAs($user)
            ->patch('/profile/notifications', array_filter([
                'email_alerts_enabled' => $email ? '1' : null,
                'push_alerts_enabled' => $push ? '1' : null,
            ]))
            ->assertRedirect('/profile');

        $this->assertSame($email, $user->fresh()->email_alerts_enabled);
        $this->assertSame($push, $user->fresh()->push_alerts_enabled);
    }

    public function test_account_settings_show_without_push_configured(): void
    {
        config(['webpush.vapid.public_key' => null]);

        $this->actingAs(User::factory()->create())
            ->get('/profile')
            ->assertOk()
            ->assertSee('name="email_alerts_enabled"', false)
            ->assertSee('name="push_alerts_enabled"', false);
    }

    #[DataProvider('settings')]
    public function test_alerts_only_use_the_channels_left_on(bool $email, bool $push): void
    {
        $user = User::factory()->make([
            'email_alerts_enabled' => $email,
            'push_alerts_enabled' => $push,
        ])->setRelation('pushSubscriptions', collect([new PushSubscription]));

        $expected = array_values(array_filter([$email ? 'mail' : null, $push ? WebPushChannel::class : null]));

        $this->assertSame($expected, (new NewEpisodeAired(Episode::factory()->create()))->via($user));
        $this->assertSame($expected, (new MovieReleased(Movie::factory()->create()))->via($user));
    }

    public function test_opening_the_link_asks_for_confirmation_and_changes_nothing(): void
    {
        $user = User::factory()->create();
        $link = $this->link($user);

        $this->get($link)
            ->assertOk()
            ->assertSee('action="'.$link.'"', false);

        $this->assertTrue($user->fresh()->email_alerts_enabled);
    }

    public function test_confirming_turns_off_email_only_without_a_csrf_token(): void
    {
        $user = User::factory()->create();
        // CSRF checks are skipped under the testing env, which would hide a
        // missing exception.
        $this->app['env'] = 'production';

        $this->post('/logout')->assertStatus(419);

        $this->post($this->link($user), ['List-Unsubscribe' => 'One-Click'])->assertOk();

        $this->assertFalse($user->fresh()->email_alerts_enabled);
        $this->assertTrue($user->fresh()->push_alerts_enabled);
    }

    public function test_an_unsigned_or_tampered_link_is_refused(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();

        $bad = [
            'unsigned' => "/unsubscribe/{$user->id}",
            'another user' => str_replace("/unsubscribe/{$user->id}?", "/unsubscribe/{$other->id}?", $this->link($user)),
            'altered signature' => $this->link($user).'0',
        ];

        foreach ($bad as $url) {
            $this->get($url)->assertForbidden();
            $this->post($url)->assertForbidden();
        }

        $this->assertTrue($user->fresh()->email_alerts_enabled);
        $this->assertTrue($other->fresh()->email_alerts_enabled);
    }

    public function test_alert_emails_carry_the_link_and_one_click_headers(): void
    {
        config(['mail.default' => 'array']);
        URL::forceRootUrl('https://tv.example.com');
        URL::forceScheme('https');
        $user = User::factory()->create();

        $notifications = [
            new NewEpisodeAired(Episode::factory()->create()),
            new MovieReleased(Movie::factory()->create()),
        ];

        foreach ($notifications as $notification) {
            $this->assertEmailOffersUnsubscribe($user, $notification);
        }
    }

    private function assertEmailOffersUnsubscribe(User $user, Notification $notification): void
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $transport->flush();

        $user->notifyNow($notification, ['mail']);

        $message = $transport->messages()->sole()->getOriginalMessage();
        $url = 'https://tv.example.com'.$this->link($user);

        $this->assertSame("<{$url}>", $message->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $message->getHeaders()->get('List-Unsubscribe-Post')->getBodyAsString());
        $this->assertStringContainsString('href="'.$url.'"', $message->getHtmlBody());
        $this->assertStringContainsString($url, $message->getTextBody());
    }

    private function link(User $user): string
    {
        return URL::signedRoute('unsubscribe.show', ['user' => $user], absolute: false);
    }
}
