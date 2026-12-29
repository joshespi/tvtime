<x-guest-layout title="Signups are closed">
    <p class="text-sm text-gray-600 dark:text-gray-400">
        {{ config('app.name') }} isn't taking new accounts right now. If you already have one, you can still log in.
    </p>

    <div class="mt-6">
        <x-action-button variant="primary" :href="route('login')">Log in</x-action-button>
    </div>
</x-guest-layout>
