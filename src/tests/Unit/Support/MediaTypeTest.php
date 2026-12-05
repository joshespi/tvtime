<?php

namespace Tests\Unit\Support;

use App\Support\MediaType;
use PHPUnit\Framework\TestCase;
use ValueError;

class MediaTypeTest extends TestCase
{
    public function test_maps_tmdb_media_types(): void
    {
        $this->assertSame(MediaType::Show, MediaType::fromTmdb('tv'));
        $this->assertSame(MediaType::Movie, MediaType::fromTmdb('movie'));
        $this->assertSame('tv', MediaType::Show->tmdbPath());
        $this->assertSame('movie', MediaType::Movie->tmdbPath());
    }

    public function test_tmdb_payload_keys_differ_per_type(): void
    {
        $this->assertSame('name', MediaType::Show->titleKey());
        $this->assertSame('title', MediaType::Movie->titleKey());
        $this->assertSame('first_air_date', MediaType::Show->dateKey());
        $this->assertSame('release_date', MediaType::Movie->dateKey());
    }

    public function test_relation_and_index_route(): void
    {
        $this->assertSame('show', MediaType::Show->relation());
        $this->assertSame('movie', MediaType::Movie->relation());
        $this->assertSame('shows.index', MediaType::Show->indexRoute());
        $this->assertSame('movies.index', MediaType::Movie->indexRoute());
    }

    public function test_labels(): void
    {
        $this->assertSame('TV', MediaType::Show->label());
        $this->assertSame('Movie', MediaType::Movie->label());
        $this->assertSame('Track', MediaType::Show->trackLabel());
        $this->assertSame('Tracking', MediaType::Show->trackedLabel());
        $this->assertSame('Add to watchlist', MediaType::Movie->trackLabel());
        $this->assertSame('Added', MediaType::Movie->trackedLabel());
    }

    public function test_badges_are_keyed_by_plain_string_for_client_side_lookup(): void
    {
        $badges = MediaType::badges();

        $this->assertSame(['show', 'movie'], array_keys($badges));
        $this->assertSame('Movie', $badges['movie']['label']);
        $this->assertStringContainsString('badge', $badges['movie']['class']);
        $this->assertStringContainsString(MediaType::Movie->classes(), $badges['movie']['class']);
        $this->assertNotSame(MediaType::Show->classes(), MediaType::Movie->classes());
    }

    public function test_of_accepts_an_enum_or_its_string_value(): void
    {
        $this->assertSame(MediaType::Movie, MediaType::of('movie'));
        $this->assertSame(MediaType::Show, MediaType::of(MediaType::Show));

        $this->expectException(ValueError::class);
        MediaType::of('tv');
    }
}
