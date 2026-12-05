@props(['userShow'])

{{-- Shared by all three shelves on /shows (Tracking, Finished, Not Tracking). --}}
<x-media-card :href="$userShow->show->detailUrl()" :poster-url="$userShow->show->posterUrl()"
              :title="$userShow->show->title" :user-rating="$userShow->rating">
    <x-slot:meta>
        <span>{{ $userShow->status->label() }}</span>
        <x-title-meta :status="$userShow->show->status" :rating="$userShow->show->vote_average" />
    </x-slot:meta>

    <x-genre-list :genres="$userShow->show->genres" />
    @if ($userShow->show->nextUpcomingEpisode)
        <p class="text-xs text-gray-500 dark:text-gray-400 mt-1 flex items-center gap-2">
            <span>Next: {{ $userShow->show->nextUpcomingEpisode->code() }}</span>
            <x-countdown :date="$userShow->show->nextUpcomingEpisode->air_date" />
        </p>
    @endif

    <x-slot:actions>
        <x-tracking-status-select :user-show="$userShow" />
        <x-remove-show-button :user-show="$userShow" />
    </x-slot:actions>
</x-media-card>
