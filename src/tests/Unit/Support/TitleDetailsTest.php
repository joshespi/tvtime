<?php

namespace Tests\Unit\Support;

use App\Models\Contracts\Title;
use App\Models\Movie;
use App\Models\Show;
use App\Support\MediaType;
use App\Support\TitleDetails;
use App\Support\TmdbImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TitleDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_from_a_show_uses_its_first_air_date(): void
    {
        $show = Show::factory()->create([
            'tmdb_id' => '1396',
            'title' => 'Breaking Bad',
            'first_air_date' => '2008-01-20',
            'trailer_key' => 'abc',
            'imdb_id' => 'tt0903747',
        ]);

        $details = TitleDetails::fromModel($show);

        $this->assertSame(MediaType::Show, $details->type);
        $this->assertSame('1396', $details->tmdbId);
        $this->assertSame('Breaking Bad', $details->title);
        $this->assertSame('2008-01-20', $details->date->toDateString());
        $this->assertSame('abc', $details->trailerKey);
        $this->assertSame('tt0903747', $details->imdbId);
    }

    public function test_from_a_movie_uses_its_release_date(): void
    {
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'release_date' => '1999-03-31', 'genres' => ['Action']]);

        $details = TitleDetails::fromModel($movie);

        $this->assertSame(MediaType::Movie, $details->type);
        $this->assertSame('1999-03-31', $details->date->toDateString());
        $this->assertSame(['Action'], $details->genres);
        $this->assertSame(TmdbImage::url($movie->poster_path, TmdbImage::SIZE_DETAIL), $details->posterUrl());
    }

    public function test_shows_and_movies_share_the_title_contract(): void
    {
        $show = Show::factory()->create(['first_air_date' => '2008-01-20']);
        $movie = Movie::factory()->create(['tmdb_id' => '603', 'release_date' => '1999-03-31']);

        $this->assertInstanceOf(Title::class, $show);
        $this->assertInstanceOf(Title::class, $movie);
        $this->assertSame('2008-01-20', $show->releaseDate()->toDateString());
        $this->assertSame('1999-03-31', $movie->releaseDate()->toDateString());
        $this->assertSame(route('shows.show', $show), $show->detailUrl());
        $this->assertSame(route('catalog.show', ['type' => 'movie', 'tmdbId' => '603']), $movie->detailUrl());
    }

    public function test_from_a_tmdb_payload(): void
    {
        $details = TitleDetails::fromTmdb([
            'id' => '603',
            'title' => 'The Matrix',
            'poster_path' => '/matrix.jpg',
            'overview' => 'A hacker...',
            'status' => 'Released',
            'vote_average' => 8,
            'genres' => ['Action'],
            'date' => '1999-03-31',
            'imdb_id' => 'tt0133093',
            'cast' => [['name' => 'Keanu Reeves', 'character' => 'Neo', 'profile_path' => null, 'imdb_id' => null]],
            'trailer_key' => 'xyz',
        ], MediaType::Movie);

        $this->assertSame(MediaType::Movie, $details->type);
        $this->assertSame('603', $details->tmdbId);
        $this->assertSame('1999-03-31', $details->date->toDateString());
        $this->assertSame(8.0, $details->voteAverage);
        $this->assertSame('Keanu Reeves', $details->cast[0]['name']);
        $this->assertSame('xyz', $details->trailerKey);
    }

    public function test_from_a_sparse_tmdb_payload_falls_back_to_empties(): void
    {
        $details = TitleDetails::fromTmdb(['id' => 1, 'title' => 'Bare', 'date' => null], MediaType::Show);

        $this->assertNull($details->date);
        $this->assertNull($details->posterUrl());
        $this->assertSame([], $details->genres);
        $this->assertSame([], $details->cast);
    }
}
