@props(['type'])

@php
    $type = \App\Support\MediaType::of($type);
@endphp

<span {{ $attributes->merge(['class' => 'align-middle '.$type->badgeClasses()]) }}>
    {{ $type->label() }}
</span>
