@props(['active'])

<a {{ $attributes->merge(['class' => 'block w-full ps-3 pe-4 py-2 border-l-4 border-transparent text-start text-base font-medium text-gray-600 dark:text-gray-300 hover:text-gray-800 dark:hover:text-gray-100 hover:bg-gray-50 dark:hover:bg-gray-700 hover:border-gray-300 dark:hover:border-gray-600 focus:outline-none focus:text-gray-800 focus:bg-gray-50 dark:focus:bg-gray-700 focus:border-gray-300 transition duration-150 ease-in-out aria-[current=page]:border-brand-400 aria-[current=page]:text-brand-700 aria-[current=page]:bg-brand-50 dark:aria-[current=page]:text-brand-300 dark:aria-[current=page]:bg-brand-500/10 aria-[current=page]:focus:text-brand-800 aria-[current=page]:focus:bg-brand-100 dark:aria-[current=page]:focus:bg-brand-500/20 aria-[current=page]:focus:border-brand-700']) }} @if ($active ?? false) aria-current="page" @endif>
    {{ $slot }}
</a>
