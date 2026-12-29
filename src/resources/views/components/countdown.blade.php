@props(['date' => null])

@php
    // The badge owns the whole "is there anything to count down to?" rule — a
    // missing or already-past date renders nothing, so call sites never guard.
    // Cast because diffInDays() returns a float, which never matches 0 or 1 below.
    $days = $date ? (int) app(\App\Support\UserClock::class)->today()->diffInDays($date->copy()->startOfDay(), false) : null;
@endphp

@if ($days !== null && $days >= 0)
    <span {{ $attributes->merge(['class' => 'badge bg-success-50 px-2.5 py-1 font-semibold text-success-800 dark:bg-success-500/15 dark:text-success-300']) }}>
        @if ($days === 0)
            Today
        @elseif ($days === 1)
            Tomorrow
        @else
            in {{ $days }} days
        @endif
    </span>
@endif
