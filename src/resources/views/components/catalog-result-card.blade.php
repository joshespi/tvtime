@props(['result', 'dismissible' => false])

@php
    $detailUrl = route('catalog.show', ['type' => $result['type'], 'tmdbId' => $result['id']]);
@endphp

<x-media-card :href="$detailUrl" :poster-url="$result['poster_url']" :title="$result['title']">
    <x-slot:meta>
        <x-media-type-badge :type="$result['type']" />
        <x-title-meta :date="$result['date']" :rating="$result['vote_average']" />
    </x-slot:meta>

    <x-genre-list :genres="$result['genres']" />
    @if ($result['overview'])
        <p class="mt-2 line-clamp-2 text-sm leading-snug text-gray-600 dark:text-gray-400">{{ $result['overview'] }}</p>
    @endif

    <x-slot:actions>
        @if ($tracked = $result['tracked'] ?? null)
            {{-- Already in the user's lists: say so instead of offering to add it
                 again, which previously read as if it had never been watched. --}}
            <x-tracked-label>{{ $tracked['label'] }}</x-tracked-label>
            @if ($action = $tracked['action'] ?? null)
                <x-row-action :action="$action" />
            @endif
        @else
            <x-track-button :type="$result['type']" :tmdb-id="$result['id']" />
            @if ($dismissible)
                {{-- Plain form, no Alpine — "not interested" just reloads the
                     section with the card gone, same as every other list action. --}}
                <form method="POST" action="{{ route('recommendations.dismiss') }}">
                    @csrf
                    <input type="hidden" name="type" value="{{ $result['type'] }}">
                    <input type="hidden" name="tmdb_id" value="{{ $result['id'] }}">
                    <x-action-button variant="ghost">Not interested</x-action-button>
                </form>
            @endif
        @endif
    </x-slot:actions>
</x-media-card>
