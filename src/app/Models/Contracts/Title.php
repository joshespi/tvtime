<?php

namespace App\Models\Contracts;

use App\Support\MediaType;
use App\Support\TmdbImage;
use Carbon\CarbonInterface;

/**
 * What a show and a movie have in common as far as callers care, so they
 * don't each work out "the release date" or "the detail page" per type.
 */
interface Title
{
    public function mediaType(): MediaType;

    /** Where this title's page lives — the tracked-show page or the movie's catalog page. */
    public function detailUrl(): string;

    /** First air date for a show, release date for a movie. */
    public function releaseDate(): ?CarbonInterface;

    public function posterUrl(string $size = TmdbImage::SIZE_CARD): ?string;
}
