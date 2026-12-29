<x-app-layout title="Watch History">
    <x-status-banner />

    <div class="flex justify-end px-1">
        <x-text-link :href="route('history.export')">Export CSV &darr;</x-text-link>
    </div>

    @if ($history->isNotEmpty())
        @foreach ($history->groupBy(fn ($entry) => $entry['watched_at']->toDateString()) as $date => $entries)
            <x-page-section :id="'watched-'.$date" :title="$entries->first()['watched_at']->format('l, F j, Y')">
                <x-card-grid>
                    @foreach ($entries as $entry)
                        <x-media-card :href="$entry['link_url']" :poster-url="$entry['poster_url']" :title="$entry['title']"
                                      :subtitle="$entry['subtitle']" poster-size="sm">
                            <x-slot:meta>
                                <x-media-type-badge :type="$entry['type']" />
                                <span>Watched {{ $entry['watched_at']->format('M j, Y') }}</span>
                            </x-slot:meta>
                            <x-slot:actions>
                                @foreach ($entry['actions'] as $action)
                                    <x-row-action :action="$action" />
                                @endforeach
                                @include('history.edit-date')
                            </x-slot:actions>
                        </x-media-card>
                    @endforeach
                </x-card-grid>
            </x-page-section>
        @endforeach

        {{ $history->links() }}
    @else
        <x-empty-state>Nothing marked watched yet.</x-empty-state>
    @endif
</x-app-layout>
