@props(['details'])

{{-- The poster + "year · status · ★ rating" + genres + blurb header, shared by
     the tracked-show detail page and the catalog preview of an untracked title.
     $details is an App\Support\TitleDetails, built from a model or a TMDB
     payload, so both callers feed it the same shape.

     The action row is the slot — including the trailer link — because the two
     pages order their controls differently, and owning the order here would
     force one of them to change. --}}
<x-card class="flex items-start gap-4">
    <x-show-poster :url="$details->posterUrl()" :alt="$details->title" size="lg" />
    <div class="min-w-0">
        <p class="media-meta mt-0 text-sm">
            <x-title-meta :date="$details->date" :status="$details->status" :rating="$details->voteAverage" />
        </p>
        <x-genre-list :genres="$details->genres" class="mt-1" />
        @if ($details->overview)
            <p class="text-sm text-gray-600 dark:text-gray-300 mt-3 leading-relaxed">{{ $details->overview }}</p>
        @endif
        <div class="mt-3 flex flex-wrap items-center gap-2">
            {{ $slot }}
        </div>
    </div>
</x-card>
