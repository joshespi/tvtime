@props(['details'])

{{-- Shared shell for the "see more details" page reached from search results
     and recommendations — show.blade.php and movie.blade.php differ only in
     what the action slot renders. $details is an App\Support\TitleDetails, so
     a tracked movie's local row and an untracked title's TMDB payload render
     the same way. The header itself is <x-title-summary>, shared with the
     tracked-show page. --}}
<x-app-layout :title="$details->title" width="max-w-3xl" spacing="space-y-6">
    <x-slot name="headingSuffix">
        <x-media-type-badge :type="$details->type" class="ms-1" />
    </x-slot>

    <x-status-banner />

    <x-text-link :href="route($details->type->indexRoute())">&larr; Back</x-text-link>

    <x-title-summary :details="$details">
        {{ $slot }}
        <x-trailer-link :trailer-key="$details->trailerKey" />
        <x-imdb-link :imdb-id="$details->imdbId" />
    </x-title-summary>

    {{ $after ?? '' }}

    <x-cast-list :cast="$details->cast" />
</x-app-layout>
