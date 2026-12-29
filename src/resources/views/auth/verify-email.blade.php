<x-guest-layout title="Check your email">
    <x-auth-session-status class="mb-4" :status="session('status')" />

    <p class="text-sm text-gray-600 dark:text-gray-400">
        We sent a link to <strong class="break-words text-gray-900 dark:text-gray-100">{{ $email }}</strong>. Open it to confirm your address and start using {{ config('app.name') }}. If it isn't there in a few minutes, check your spam folder or send another.
    </p>

    <p class="mt-4 text-sm text-gray-600 dark:text-gray-400">
        Wrong address? <x-text-link :href="route('profile.edit')">Change it on your profile</x-text-link>
    </p>

    <div class="mt-6 flex flex-wrap items-center justify-between gap-3">
        <form method="POST" action="{{ route('verification.send') }}">
            @csrf
            <x-primary-button>Send another link</x-primary-button>
        </form>

        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <x-secondary-button type="submit">Log out</x-secondary-button>
        </form>
    </div>
</x-guest-layout>
