{{-- The green "✓ already in your lists" note. --}}
<span {{ $attributes->merge(['class' => 'text-xs text-success-700 dark:text-success-400']) }}>&#10003; {{ $slot }}</span>
