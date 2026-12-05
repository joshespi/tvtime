@props(['action'])

{{-- One list-row action: {label, url, method?, fields?, variant?}.
     method defaults to POST; GET renders a plain link, anything else is a
     form with method spoofing. Producers: HistoryController, CatalogSearchService. --}}
@php
    $method = strtoupper($action['method'] ?? 'POST');
@endphp

@if ($method === 'GET')
    <x-text-link :href="$action['url']" size="text-xs">{{ $action['label'] }}</x-text-link>
@else
    <form method="POST" action="{{ $action['url'] }}">
        @csrf
        @if ($method !== 'POST')
            @method($method)
        @endif
        @foreach ($action['fields'] ?? [] as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <x-action-button :variant="$action['variant'] ?? 'secondary'">{{ $action['label'] }}</x-action-button>
    </form>
@endif
