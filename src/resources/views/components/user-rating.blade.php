@props(['rating' => null])

{{-- "Your rating: 7/10", as a bare span for a .media-meta row. The one place
     the viewer's own score is worded, so cards can't phrase it differently. --}}
@if ($rating)
    <span>Your rating: {{ $rating }}/{{ \App\Support\Rating::MAX }}</span>
@endif
