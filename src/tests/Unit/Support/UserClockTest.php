<?php

namespace Tests\Unit\Support;

use App\Models\User;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use RuntimeException;
use Tests\TestCase;

class UserClockTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-02-01 02:00:00');
    }

    public function test_today_is_the_users_date_at_midnight_utc(): void
    {
        $clock = $this->clockFor('America/Denver');

        $this->assertSame('2026-01-31T00:00:00+00:00', $clock->today()->toIso8601String());
        $this->assertSame('2026-01-31 19:00', $clock->now()->format('Y-m-d H:i'));
    }

    public function test_to_local_converts_a_copy_and_passes_null_through(): void
    {
        $clock = $this->clockFor('Pacific/Auckland');
        $utc = Carbon::parse('2026-01-31 13:00:00');

        $this->assertSame('2026-02-01 02:00', $clock->toLocal($utc)->format('Y-m-d H:i'));
        $this->assertSame('2026-01-31 13:00', $utc->format('Y-m-d H:i'));
        $this->assertNull($clock->toLocal(null));
    }

    public function test_falls_back_to_the_schedule_zone_without_a_user_or_a_saved_zone(): void
    {
        config(['app.schedule_timezone' => 'Pacific/Honolulu']);

        $this->assertSame('Pacific/Honolulu', (new UserClock)->timezone());
        $this->assertSame('Pacific/Honolulu', $this->clockFor(null)->timezone());
    }

    public function test_for_switches_user_and_returns_the_callbacks_value(): void
    {
        $clock = $this->clockFor('America/Denver');

        $inner = $clock->for(new User(['timezone' => 'Pacific/Auckland']), fn () => $clock->timezone());

        $this->assertSame('Pacific/Auckland', $inner);
        $this->assertSame('America/Denver', $clock->timezone());
    }

    public function test_for_restores_the_previous_user_after_an_exception(): void
    {
        $clock = $this->clockFor('America/Denver');

        try {
            $clock->for(new User(['timezone' => 'Pacific/Auckland']), fn () => throw new RuntimeException('boom'));
            $this->fail('The exception should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('America/Denver', $clock->timezone());
    }

    public function test_a_moved_timestamp_is_noon_there_but_never_in_the_future(): void
    {
        $this->travelTo('2026-02-01 15:00:00'); // 8am in Denver
        $clock = $this->clockFor('America/Denver');
        $watchedAt = Carbon::parse('2026-01-31 03:00:00'); // Jan 30 in Denver

        $this->assertSame('2026-01-15 19:00:00', $clock->timestampOnDate($watchedAt, '2026-01-15')->toDateTimeString());
        $this->assertSame('2026-02-01 15:00:00', $clock->timestampOnDate($watchedAt, '2026-02-01')->toDateTimeString());
        $this->assertNull($clock->timestampOnDate($watchedAt, '2026-01-30'));
    }

    private function clockFor(?string $timezone): UserClock
    {
        $clock = new UserClock;
        $clock->setUser(new User(['timezone' => $timezone]));

        return $clock;
    }
}
