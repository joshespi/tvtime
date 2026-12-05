@props(['date' => null, 'status' => null, 'rating' => null])

{{-- Year, status and community rating, as bare spans for a .media-meta row (or
     any flex-wrap container) — shared by search results and the detail header
     so the same data can't render two ways. --}}
@if ($date)
    <span>{{ \Illuminate\Support\Carbon::parse($date)->format('Y') }}</span>
@endif
@if ($status)
    <span>{{ $status }}</span>
@endif
@if ($rating)
    <span><span aria-hidden="true" class="text-amber-600 dark:text-amber-300">&#9733;</span> <span class="sr-only">Community rating</span> {{ number_format($rating, 1) }}</span>
@endif
