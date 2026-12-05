<?php

namespace App\Support;

/**
 * The two kinds of title the app tracks, and everything that differs between
 * them — TMDB paths and field names, the tracked-row relation, routes, wording
 * and badge colours — so a type's quirks live in one place instead of in
 * `=== 'movie'` ternaries across the app.
 *
 * The badge colours live here (rather than inside <x-media-type-badge>) because
 * the search typeahead renders its badge client-side and so needs the class
 * strings as values (see badges()), and the calendar paints its day chips with
 * the same palette. Client-side code still receives the plain string values.
 */
enum MediaType: string
{
    case Show = 'show';
    case Movie = 'movie';

    /** From TMDB's own `media_type` / path segment ('tv' or 'movie'). */
    public static function fromTmdb(string $tmdbType): self
    {
        return match ($tmdbType) {
            'tv' => self::Show,
            'movie' => self::Movie,
        };
    }

    /** Accepts either form, for views fed both enums and the plain strings TMDB result arrays carry. */
    public static function of(self|string $type): self
    {
        return $type instanceof self ? $type : self::from($type);
    }

    /** TMDB's path segment for this type: /tv/{id} vs /movie/{id}. */
    public function tmdbPath(): string
    {
        return match ($this) {
            self::Show => 'tv',
            self::Movie => 'movie',
        };
    }

    /** The TMDB payload key holding the title. */
    public function titleKey(): string
    {
        return match ($this) {
            self::Show => 'name',
            self::Movie => 'title',
        };
    }

    /** The TMDB payload key holding the release date — also the local model's date column. */
    public function dateKey(): string
    {
        return match ($this) {
            self::Show => 'first_air_date',
            self::Movie => 'release_date',
        };
    }

    /** The catalog relation on UserShow / UserMovie (`show` / `movie`). */
    public function relation(): string
    {
        return $this->value;
    }

    /** The user's own list for this type — where a catalog page belongs in the nav. */
    public function indexRoute(): string
    {
        return match ($this) {
            self::Show => 'shows.index',
            self::Movie => 'movies.index',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Show => 'TV',
            self::Movie => 'Movie',
        };
    }

    /** Just the colour pair — the calendar uses it for its chips and legend. */
    public function classes(): string
    {
        return match ($this) {
            self::Show => 'bg-teal-100 dark:bg-teal-500/10 text-teal-800 dark:text-teal-300',
            self::Movie => 'bg-amber-100 dark:bg-amber-500/10 text-amber-800 dark:text-amber-300',
        };
    }

    /** The full pill — palette plus shape — shared by <x-media-type-badge> and the typeahead. */
    public function badgeClasses(): string
    {
        return 'badge text-[10px] uppercase tracking-wide '.$this->classes();
    }

    /** @return array<string, array{class: string, label: string}> every type's badge, keyed by type value, for client-side lookup. */
    public static function badges(): array
    {
        return collect(self::cases())
            ->mapWithKeys(fn (self $type) => [$type->value => [
                'class' => $type->badgeClasses(),
                'label' => $type->label(),
            ]])
            ->all();
    }

    /** The track button's call to action. */
    public function trackLabel(): string
    {
        return match ($this) {
            self::Show => 'Track',
            self::Movie => 'Add to watchlist',
        };
    }

    /** The track button once it has worked. */
    public function trackedLabel(): string
    {
        return match ($this) {
            self::Show => 'Tracking',
            self::Movie => 'Added',
        };
    }
}
