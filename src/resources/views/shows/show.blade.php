<x-app-layout :title="$show->title" width="max-w-3xl" spacing="space-y-6">
    <x-status-banner />

    <x-text-link :href="route('shows.index')">&larr; My Shows</x-text-link>

    <x-title-summary :details="\App\Support\TitleDetails::fromModel($show)">
        <x-tracking-status-select :user-show="$userShow" />
        <x-trailer-link :trailer-key="$show->trailer_key" />
        <x-imdb-link :imdb-id="$show->imdb_id" />
        <x-remove-show-button :user-show="$userShow" />
        @unless ($userShow->status->isActive())
            <span class="basis-full text-xs text-gray-500 dark:text-gray-400">No dashboard entries, calendar dates or notifications.</span>
        @endunless
    </x-title-summary>

    <x-card>
        <x-rating-form :rating="$userShow->rating" :note="$userShow->note" :action="route('shows.update-rating', $userShow)" />
    </x-card>

    <x-cast-list :cast="$show->cast" />

    @forelse ($seasons as $season => ['episodes' => $episodes, 'total' => $total, 'watched' => $watchedCount, 'hasAiredUnwatched' => $hasAiredUnwatched])
        {{-- Native <details>, like <x-collapsible-section>: folds without JS.
             Which season starts open is picked in the controller. --}}
        <x-card padding="none" class="relative">
        <details id="season-{{ $season }}" @if ($season === $openSeason) open @endif class="group">
            <summary class="flex cursor-pointer items-center gap-3 px-6 py-3 {{ $hasAiredUnwatched ? 'pe-44' : '' }} list-none [&::-webkit-details-marker]:hidden focus:outline-none focus-visible:ring-2 focus-visible:ring-brand-500 rounded-lg">
                <x-disclosure-chevron class="text-gray-400" />
                <h3 class="font-semibold text-gray-900 dark:text-gray-100">Season {{ $season }}</h3>
                <span class="text-sm {{ $watchedCount === $total ? 'text-success-600 dark:text-success-400' : 'text-gray-500 dark:text-gray-400' }}">
                    {{ $watchedCount }}/{{ $total }}
                </span>
            </summary>
            <ul class="divide-y divide-gray-100 dark:divide-gray-700 border-t border-gray-100 dark:border-gray-700">
                @foreach ($episodes as $episode)
                    @php($upcoming = $episode->isUpcoming())
                    <li id="episode-{{ $episode->id }}" class="px-6 py-3 flex items-center justify-between gap-4 scroll-mt-4 {{ $upcoming ? 'opacity-60' : '' }}">
                        <div class="min-w-0">
                            <p class="text-sm font-medium {{ $episode->watched ? 'text-gray-500 dark:text-gray-400' : 'text-gray-900 dark:text-gray-100' }}">
                                E{{ $episode->episode_number }}
                                @if ($episode->title)
                                    — {{ $episode->title }}
                                @endif
                            </p>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                {{ $episode->air_date ? $episode->air_date->format('M j, Y') : 'Air date unknown' }}
                            </p>
                        </div>
                        <div class="shrink-0 flex items-center gap-2">
                            @if ($upcoming && ! $episode->watched)
                                <x-countdown :date="$episode->air_date" />
                            @else
                                <x-episode-watched-button :episode="$episode" :watched="$episode->watched"
                                    :mark-through="! $episode->watched && $episode->hasUnwatchedBefore" />
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </details>
        @if ($hasAiredUnwatched)
            {{-- Sibling of the <details>, not inside its <summary>: interactive content
                 nested in a summary is invalid and unreachable for some AT. --}}
            <form method="POST" action="{{ route('seasons.mark-watched', ['show' => $show, 'season' => $season]) }}" class="absolute end-4 top-1.5">
                @csrf
                <x-action-button>Mark season watched</x-action-button>
            </form>
        @endif
        </x-card>
    @empty
        <x-empty-state>No episode data yet for this show.</x-empty-state>
    @endforelse

</x-app-layout>
