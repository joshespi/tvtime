@props(['userMovie', 'compact' => false])

{{-- The shared movie card: watchlist, Finished shelf and the dashboard all use
     it, differing only in the buttons passed as the slot. `compact` is the
     dashboard's denser variant — smaller poster, no genres or blurb — because
     Up Next is a "what's on deck" list rather than something to browse. --}}
@php
    $movie = $userMovie->movie;
@endphp

<x-media-card :href="$movie->detailUrl()" :poster-url="$movie->posterUrl()" :title="$movie->title"
              :poster-size="$compact ? 'sm' : 'md'" :user-rating="$userMovie->rating">
    <x-slot:meta>
        <x-title-meta :date="$movie->release_date" :status="$compact ? null : $movie->status"
                      :rating="$movie->vote_average" />
        <x-countdown :date="$movie->release_date" />
    </x-slot:meta>

    @unless ($compact)
        <x-genre-list :genres="$movie->genres" />
    @endunless
    @if ($seen = $userMovie->seenPhrase())
        <x-tracked-label class="mt-1 block">{{ $seen }}</x-tracked-label>
    @endif
    @if (! $compact && $movie->overview)
        <p class="text-sm text-gray-500 dark:text-gray-400 mt-1 line-clamp-2">{{ $movie->overview }}</p>
    @endif

    <x-slot:actions>{{ $slot }}</x-slot:actions>
</x-media-card>
