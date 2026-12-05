<?php

namespace Tests\Unit\Support;

use App\Support\MediaType;
use App\Support\NavItems;
use Tests\TestCase;

class NavItemsTest extends TestCase
{
    private function item(string $route): array
    {
        foreach (NavItems::all() as $item) {
            if ($item['route'] === $route) {
                return $item;
            }
        }

        $this->fail("No nav item for {$route}");
    }

    public function test_dashboard_is_active_on_dashboard_and_airing_soon(): void
    {
        $dashboard = $this->item('dashboard');

        $this->assertTrue(NavItems::isActive($dashboard, 'dashboard'));
        $this->assertTrue(NavItems::isActive($dashboard, 'airing-soon.index'));
        $this->assertFalse(NavItems::isActive($dashboard, 'shows.index'));
    }

    public function test_list_items_match_their_wildcard_patterns(): void
    {
        $this->assertTrue(NavItems::isActive($this->item('shows.index'), 'shows.show'));
        $this->assertTrue(NavItems::isActive($this->item('history.index'), 'history.index'));
        $this->assertFalse(NavItems::isActive($this->item('movies.index'), 'shows.index'));
    }

    public function test_catalog_page_lights_its_types_list_for_enum_or_string(): void
    {
        $shows = $this->item('shows.index');
        $movies = $this->item('movies.index');

        $this->assertTrue(NavItems::isActive($shows, 'catalog.show', MediaType::Show));
        $this->assertFalse(NavItems::isActive($movies, 'catalog.show', MediaType::Show));
        $this->assertTrue(NavItems::isActive($movies, 'catalog.show', 'movie'));
        $this->assertFalse(NavItems::isActive($shows, 'catalog.show', 'movie'));
        $this->assertFalse(NavItems::isActive($this->item('dashboard'), 'catalog.show', MediaType::Show));
    }

    public function test_nothing_is_active_without_a_route(): void
    {
        $this->assertFalse(NavItems::isActive($this->item('dashboard'), null));
    }

    public function test_tabs_exclude_history(): void
    {
        $routes = array_column(NavItems::tabs(), 'route');

        $this->assertSame(['dashboard', 'shows.index', 'movies.index', 'calendar.index'], $routes);
    }
}
