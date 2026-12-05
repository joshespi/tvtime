@props([
    'href',
    'posterUrl' => null,
    'title',
    'posterSize' => 'md',
    'subtitle' => null,
    'userRating' => null,
    'metaClass' => '',
])

{{-- The shell every list card shares: poster, media-title link, a .media-meta
     row, and an action row, with one set of gaps.

     Slots:
       meta     bare spans for the .media-meta row (year, status, <x-title-meta>…).
                $userRating, when set, is appended to it as "Your rating".
       default  anything else under the meta row (genres, blurb, tracked label).
       actions  buttons/forms; rendered in a wrapping row pinned to the bottom.
     $subtitle is a plain line between the title and the meta row. --}}
<x-card {{ $attributes->merge(['class' => 'flex items-start gap-4']) }}>
    <x-show-poster :url="$posterUrl" :alt="$title" :href="$href" :size="$posterSize" />
    <div class="min-w-0 flex-1 flex flex-col gap-2 self-stretch">
        <div class="min-w-0">
            <a href="{{ $href }}" class="media-title">{{ $title }}</a>
            @if ($subtitle)
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $subtitle }}</p>
            @endif
            @if (isset($meta) || $userRating)
                <p class="media-meta {{ $metaClass }}">
                    {{ $meta ?? '' }}
                    <x-user-rating :rating="$userRating" />
                </p>
            @endif
            {{ $slot }}
        </div>
        @if (isset($actions) && $actions->hasActualContent())
            <div class="mt-auto flex flex-wrap items-center gap-2">
                {{ $actions }}
            </div>
        @endif
    </div>
</x-card>
