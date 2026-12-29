<x-guest-layout title="Email alerts">
    @if ($done)
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('Email alerts are off. You can turn them back on from your profile.') }}
        </p>
    @else
        <p class="text-sm text-gray-600 dark:text-gray-400">
            {{ __('Stop getting emails about new episodes and movie releases?') }}
        </p>

        {{-- Posts back to the signed URL. No CSRF token: the route is exempt. --}}
        <form method="POST" action="{{ request()->getRequestUri() }}" class="mt-4">
            <x-primary-button>{{ __('Turn off email alerts') }}</x-primary-button>
        </form>
    @endif
</x-guest-layout>
