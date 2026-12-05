{{-- The ">" that turns to "v" when its <details> opens. Goes inside the
     <summary>; the <details> needs the `group` class. Colour comes from the
     caller's class. --}}
<svg {{ $attributes->merge(['class' => 'h-4 w-4 shrink-0 motion-safe:transition-transform group-open:rotate-90']) }} fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
    <path stroke-linecap="round" stroke-linejoin="round" d="m9 5 7 7-7 7" />
</svg>
