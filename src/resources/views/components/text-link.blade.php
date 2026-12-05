@props(['href', 'size' => 'text-sm'])

<a href="{{ $href }}" {{ $attributes->merge(['class' => $size.' text-brand-600 dark:text-brand-400 hover:underline']) }}>{{ $slot }}</a>
