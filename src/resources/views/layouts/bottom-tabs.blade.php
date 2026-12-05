@php
    // Phone-only tab bar for the four places visited constantly; History and
    // Profile stay behind the hamburger. Items come from App\Support\NavItems.
    $tabs = \App\Support\NavItems::tabs();
@endphp

{{-- env(safe-area-inset-bottom) keeps the labels clear of the iPhone home
     indicator in the installed app; it is 0 everywhere else. --}}
<nav aria-label="Primary" class="nav:hidden fixed inset-x-0 bottom-0 z-40 bg-white/95 dark:bg-gray-800/95 backdrop-blur border-t border-gray-200 dark:border-gray-700 pb-[env(safe-area-inset-bottom)]">
    <ul class="grid grid-cols-4">
        @foreach ($tabs as $tab)
            <li>
                <a href="{{ route($tab['route']) }}" @if (\App\Support\NavItems::isCurrent($tab)) aria-current="page" @endif
                   class="group flex flex-col items-center gap-0.5 py-2 text-[11px] font-medium text-gray-500 dark:text-gray-400 aria-[current=page]:text-brand-600 dark:aria-[current=page]:text-brand-400">
                    <span class="rounded-full px-4 py-0.5 group-aria-[current=page]:bg-brand-50 dark:group-aria-[current=page]:bg-brand-900">
                        <svg class="h-5 w-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                            <path d="{{ $tab['icon'] }}" />
                        </svg>
                    </span>
                    {{ $tab['tabLabel'] }}
                </a>
            </li>
        @endforeach
    </ul>
</nav>
