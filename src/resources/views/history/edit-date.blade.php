{{-- Native <details> and date input, so correcting a date needs no JavaScript.
     A rejected date reopens the form on its own entry, and autofocus brings the
     browser to it on a long page. Expects $entry and $today. --}}
@php
    $dateErrors = $errors->getBag($entry['date_errors']);
    $inputId = $entry['date_errors'].'-date';
    $current = $entry['watched_at']->toDateString();
@endphp

<details class="open:w-full" @if ($dateErrors->isNotEmpty()) open @endif>
    <summary class="{{ \App\Support\ButtonStyle::classes('secondary') }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
        Edit date<span class="sr-only"> for {{ $entry['title'] }} {{ $entry['subtitle'] }}</span>
    </summary>
    <form method="POST" action="{{ $entry['date_url'] }}" class="mt-2 space-y-2">
        @csrf
        @method('PATCH')
        <x-input-label :for="$inputId" value="Watched on" />
        <div class="flex flex-wrap items-center gap-2">
            <x-text-input type="date" name="watched_date" :id="$inputId" class="text-sm dark:[color-scheme:dark]" required
                          min="1970-01-02" :max="$today"
                          :value="$dateErrors->isNotEmpty() ? old('watched_date') : $current"
                          :autofocus="$dateErrors->isNotEmpty()"
                          :aria-invalid="$dateErrors->isNotEmpty() ? 'true' : null"
                          :aria-describedby="$dateErrors->isNotEmpty() ? $inputId.'-error' : null" />
            <x-action-button variant="primary">Save date</x-action-button>
        </div>
        <x-input-error :messages="$dateErrors->get('watched_date')" :id="$inputId.'-error'" />
    </form>
</details>
