<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\FakesTmdb;
use Tests\TestCase;

class NavigationActiveStateTest extends TestCase
{
    use FakesTmdb;
    use RefreshDatabase;

    /** Paths of the desktop top-nav links marked aria-current. */
    private function activeDesktopLinks(string $html): array
    {
        preg_match_all('#<a class="[^"]*whitespace-nowrap[^"]*"\s+href="https?://[^/"]+(/[^"]*)"\s+aria-current="page"#', $html, $m);

        return $m[1];
    }

    public function test_airing_soon_marks_dashboard_active_on_desktop(): void
    {
        $response = $this->actingAs(User::factory()->create())->get('/airing-soon');

        $response->assertOk();
        $this->assertSame(['/dashboard'], $this->activeDesktopLinks($response->getContent()));
    }

    public function test_show_catalog_page_marks_shows_active_on_desktop(): void
    {
        $this->fakeTmdbShow();

        $response = $this->actingAs(User::factory()->create())->get('/catalog/show/1396');

        $response->assertOk();
        $this->assertSame(['/shows'], $this->activeDesktopLinks($response->getContent()));
    }

    public function test_movie_catalog_page_marks_movies_active_on_desktop(): void
    {
        $this->fakeTmdbMovie();

        $response = $this->actingAs(User::factory()->create())->get('/catalog/movie/603');

        $response->assertOk();
        $this->assertSame(['/movies'], $this->activeDesktopLinks($response->getContent()));
    }
}
