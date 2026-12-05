<x-app-layout title="Watch History">
    <x-status-banner />

    <div class="flex justify-end px-1">
        <x-text-link :href="route('history.export')">Export CSV &darr;</x-text-link>
    </div>

    @if ($history->isNotEmpty())
        <x-card-grid>
            @foreach ($history as $entry)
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
                    </x-slot:actions>
                </x-media-card>
            @endforeach
        </x-card-grid>

        @if ($truncated)
            <p class="text-xs text-gray-500 dark:text-gray-400 text-center">Showing your latest {{ $limit }} entries — export the CSV for the full history.</p>
        @endif
    @else
        <x-empty-state>Nothing marked watched yet.</x-empty-state>
    @endif
</x-app-layout>
