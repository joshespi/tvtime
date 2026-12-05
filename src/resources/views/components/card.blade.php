@props(['padding' => 'default'])

@php
    // Named sizes rather than free-form class strings, so panels can't drift
    // apart from page to page.
    $paddings = [
        'none' => '',
        'compact' => 'p-2 sm:p-3',
        'default' => 'p-4 sm:p-5',
        'roomy' => 'p-4 sm:p-8',
        'spacious' => 'p-6',
        'airy' => 'px-6 py-10',
    ];
@endphp

{{-- The panel surface every list card, detail header and stat tile sits on.
     Extracted for the same reason as <x-card-grid>: a border, radius or
     dark-mode tweak is one edit rather than thirty identical class strings that
     can silently drift apart. --}}
<div {{ $attributes->merge(['class' => 'min-w-0 rounded-lg border border-gray-200 bg-white shadow-[0_2px_4px_rgb(50_32_20/0.04)] dark:border-gray-700 dark:bg-gray-800 '.($paddings[$padding] ?? $paddings['default'])]) }}>
    {{ $slot }}
</div>
