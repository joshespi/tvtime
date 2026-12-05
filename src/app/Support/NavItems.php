<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * The one list of primary nav destinations. The desktop bar, the hamburger
 * menu and the phone tab bar all render from it and share one active rule.
 *
 * Each item: route, label (desktop/menu), tabLabel (phone), patterns (route
 * names that light it up, '*' wildcards ok), catalog (a catalog page of this
 * type lights it up), tab (shown in the phone tab bar), icon (24x24 outline
 * path, tab items only).
 */
class NavItems
{
    /**
     * @return list<array{route: string, label: string, tabLabel: string, patterns: list<string>, catalog: ?MediaType, tab: bool, icon: ?string}>
     */
    public static function all(): array
    {
        return [
            [
                'route' => 'dashboard',
                'label' => __('Dashboard'),
                'tabLabel' => __('Dashboard'),
                'patterns' => ['dashboard', 'airing-soon.*'],
                'catalog' => null,
                'tab' => true,
                'icon' => 'M2.25 12l8.954-8.955a1.126 1.126 0 011.591 0L21.75 12M4.5 9.75v10.125c0 .621.504 1.125 1.125 1.125H9.75v-4.875c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125V21h4.125c.621 0 1.125-.504 1.125-1.125V9.75M8.25 21h8.25',
            ],
            [
                'route' => 'shows.index',
                'label' => __('My Shows'),
                'tabLabel' => __('Shows'),
                'patterns' => ['shows.*'],
                'catalog' => MediaType::Show,
                'tab' => true,
                'icon' => 'M6 20.25h12m-7.5-3v3m3-3v3m-10.125-3h17.25c.621 0 1.125-.504 1.125-1.125V4.875c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v11.25c0 .621.504 1.125 1.125 1.125z',
            ],
            [
                'route' => 'movies.index',
                'label' => __('My Movies'),
                'tabLabel' => __('Movies'),
                'patterns' => ['movies.*'],
                'catalog' => MediaType::Movie,
                'tab' => true,
                'icon' => 'M3.75 4.5h16.5v15H3.75zM7.5 4.5v15M16.5 4.5v15M3.75 9h3.75M3.75 15h3.75M16.5 9h3.75M16.5 15h3.75',
            ],
            [
                'route' => 'calendar.index',
                'label' => __('Calendar'),
                'tabLabel' => __('Calendar'),
                'patterns' => ['calendar.*'],
                'catalog' => null,
                'tab' => true,
                'icon' => 'M6.75 3v2.25M17.25 3v2.25M3 18.75V7.5a2.25 2.25 0 012.25-2.25h13.5A2.25 2.25 0 0121 7.5v11.25m-18 0A2.25 2.25 0 005.25 21h13.5A2.25 2.25 0 0021 18.75m-18 0v-7.5A2.25 2.25 0 015.25 9h13.5A2.25 2.25 0 0121 11.25v7.5',
            ],
            [
                'route' => 'history.index',
                'label' => __('History'),
                'tabLabel' => __('History'),
                'patterns' => ['history.*'],
                'catalog' => null,
                'tab' => false,
                'icon' => null,
            ],
        ];
    }

    /** Items for the phone tab bar (History stays behind the hamburger). */
    public static function tabs(): array
    {
        return array_values(array_filter(self::all(), fn (array $item) => $item['tab']));
    }

    /**
     * The shared active rule. A catalog page has no entry of its own; it
     * lights up its type's list. $type is the {type} route param: the
     * MediaType enum once bound, or a raw string.
     */
    public static function isActive(array $item, ?string $routeName, MediaType|string|null $type = null): bool
    {
        if ($routeName === null) {
            return false;
        }

        if ($routeName === 'catalog.show') {
            return $item['catalog'] !== null
                && $item['catalog'] === (is_string($type) ? MediaType::tryFrom($type) : $type);
        }

        return Str::is($item['patterns'], $routeName);
    }

    /** Active rule for the current request. */
    public static function isCurrent(array $item): bool
    {
        $route = request()->route();

        return self::isActive($item, $route?->getName(), $route?->parameter('type'));
    }
}
