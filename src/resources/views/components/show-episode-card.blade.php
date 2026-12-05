{{-- A tracked show with one episode's details in the $meta slot, and any action
     (e.g. mark-watched) in the default slot. The optional $label slot (the
     episode code) takes its own line above the rest of the meta. --}}
@props(['show'])

<x-media-card :href="$show->detailUrl()" :poster-url="$show->posterUrl()" :title="$show->title"
              poster-size="sm" meta-class="text-sm leading-snug">
    <x-slot:meta>
        @isset($label)
            <span class="basis-full">{{ $label }}</span>
        @endisset
        {{ $meta }}
    </x-slot:meta>
    <x-slot:actions>{{ $slot }}</x-slot:actions>
</x-media-card>
