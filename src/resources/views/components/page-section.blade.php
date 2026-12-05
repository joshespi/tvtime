@props(['id', 'title'])

{{-- A labelled dashboard-style section: the heading's id and the section's
     aria-labelledby are derived from one prop so they can't drift. An optional
     `action` slot sits opposite the heading (e.g. "See all"). --}}
<section aria-labelledby="{{ $id }}" {{ $attributes->merge(['class' => 'space-y-3']) }}>
    @isset($action)
        <div class="flex items-center justify-between gap-3">
            <x-section-heading :id="$id">{{ $title }}</x-section-heading>
            {{ $action }}
        </div>
    @else
        <x-section-heading :id="$id">{{ $title }}</x-section-heading>
    @endisset
    {{ $slot }}
</section>
