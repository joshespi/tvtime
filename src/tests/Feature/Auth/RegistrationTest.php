<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $response = $this->get('/register');

        $response->assertStatus(200);
    }

    public function test_new_users_can_register(): void
    {
        $response = $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
        ]);

        $this->assertAuthenticated();
        $response->assertRedirect(route('dashboard', absolute: false));
    }

    #[DataProvider('submittedTimezones')]
    public function test_signup_keeps_a_valid_zone_and_ignores_a_bad_one(mixed $submitted, ?string $saved): void
    {
        $this->post('/register', [
            'name' => 'Test User',
            'email' => 'test@example.com',
            'password' => 'password',
            'password_confirmation' => 'password',
            'timezone' => $submitted,
        ])->assertSessionHasNoErrors();

        $this->assertAuthenticated();
        $this->assertSame($saved, User::sole()->timezone);
    }

    /** @return array<string, array{0: mixed, 1: ?string}> */
    public static function submittedTimezones(): array
    {
        return [
            'valid' => ['Pacific/Auckland', 'Pacific/Auckland'],
            'older alias' => ['Asia/Calcutta', 'Asia/Calcutta'],
            'unknown' => ['Mars/Olympus_Mons', null],
            'empty' => ['', null],
            'not a string' => [['UTC'], null],
        ];
    }
}
