<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\ConfirmEmailAddress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SignupProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
    }

    /** Signs up as a new guest from $ip. */
    private function signUp(array $input = [], string $ip = '203.0.113.1'): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->withServerVariables(['REMOTE_ADDR' => $ip])->post('/register', $input + [
            'name' => 'Test User',
            'email' => fake()->unique()->safeEmail(),
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);
    }

    public function test_signup_sends_one_confirmation_message(): void
    {
        $this->signUp()->assertRedirect(route('dashboard'));

        $user = User::sole();
        $this->assertFalse($user->hasVerifiedEmail());
        Notification::assertSentToTimes($user, ConfirmEmailAddress::class, 1);
    }

    public function test_closed_signups_show_a_plain_page_and_refuse_the_form(): void
    {
        config(['app.registration_enabled' => false]);

        $this->get('/register')->assertOk()->assertSee('Signups are closed')->assertDontSee('password_confirmation');
        $this->signUp()->assertForbidden()->assertSee('Signups are closed');

        $this->assertSame(0, User::count());
        Notification::assertNothingSent();
    }

    public function test_signup_links_are_hidden_when_closed(): void
    {
        $this->get('/')->assertSee(route('register'));

        config(['app.registration_enabled' => false]);

        $this->get('/')->assertDontSee(route('register'))->assertSee(route('login'));
        $this->get('/login')->assertDontSee(route('register'));
    }

    #[DataProvider('settings')]
    public function test_the_setting_is_read_safely(?string $value, bool $open): void
    {
        $repository = Env::getRepository();
        $original = $_SERVER['REGISTRATION_ENABLED'] ?? null;
        $originalEnv = $_ENV['REGISTRATION_ENABLED'] ?? null;

        try {
            unset($_SERVER['REGISTRATION_ENABLED'], $_ENV['REGISTRATION_ENABLED']);
            putenv('REGISTRATION_ENABLED');

            if ($value !== null) {
                $_SERVER['REGISTRATION_ENABLED'] = $value;
            }

            $this->assertSame($value, $repository->get('REGISTRATION_ENABLED'));
            $this->assertSame($open, (require config_path('app.php'))['registration_enabled']);
        } finally {
            $_SERVER['REGISTRATION_ENABLED'] = $original;
            $_ENV['REGISTRATION_ENABLED'] = $originalEnv;
            putenv("REGISTRATION_ENABLED={$originalEnv}");
        }
    }

    /** @return array<string, array{0: ?string, 1: bool}> */
    public static function settings(): array
    {
        return [
            'unset' => [null, true],
            'empty' => ['', true],
            'true' => ['true', true],
            'one' => ['1', true],
            'false' => ['false', false],
            'zero' => ['0', false],
            'off' => ['off', false],
            'typo' => ['flase', false],
        ];
    }

    public function test_an_address_can_create_five_accounts_an_hour(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->signUp()->assertRedirect(route('dashboard'));
        }

        $this->signUp()->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertSame(5, User::count());

        $this->signUp(ip: '203.0.113.2')->assertRedirect(route('dashboard'));

        $this->travel(61)->minutes();
        $this->signUp()->assertRedirect(route('dashboard'));
    }

    public function test_failed_validation_does_not_use_up_the_signups(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->signUp(['password_confirmation' => 'different'])->assertSessionHasErrors('password');
        }

        $this->signUp()->assertRedirect(route('dashboard'));
        $this->assertSame(1, User::count());
    }

    public function test_attempts_of_any_kind_are_capped(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->signUp(['email' => 'not-an-email'])->assertSessionHasErrors('email');
        }

        $this->signUp()->assertTooManyRequests();
        $this->assertSame(0, User::count());
    }

    public function test_the_trap_field_looks_like_success_but_creates_nothing(): void
    {
        $this->signUp(['contact_reason' => 'Buy now'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('dashboard'));

        $this->assertGuest();
        $this->assertSame(0, User::count());
        Notification::assertNothingSent();
    }

    public function test_the_trap_field_is_hidden_from_people(): void
    {
        $this->get('/register')->assertSeeInOrder([
            '<div class="hidden" aria-hidden="true">', 'name="contact_reason"', 'tabindex="-1"', 'autocomplete="off"',
        ], escape: false);
    }
}
