<x-app-layout title="Profile" spacing="space-y-6">
    @unless ($user->hasVerifiedEmail())
        <x-card padding="roomy">
            <div class="max-w-xl">
                <x-section-heading>Confirm your email</x-section-heading>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                    We sent a link to <strong class="break-words">{{ $user->email }}</strong>. Open it to use the rest of {{ config('app.name') }}. If that address is wrong, change it below.
                </p>
                <form method="POST" action="{{ route('verification.send') }}" class="mt-4">
                    @csrf
                    <x-primary-button>Send another link</x-primary-button>
                </form>
            </div>
        </x-card>
    @endunless

    <x-card padding="roomy">
        <div class="max-w-xl">
            @include('profile.partials.update-profile-information-form')
        </div>
    </x-card>

    {{-- These need a confirmed email, so they'd only bounce. --}}
    @if ($user->hasVerifiedEmail())
        <x-card padding="roomy">
            <div class="max-w-xl flex items-center justify-between gap-4">
                <div>
                    <x-section-heading>Your Stats</x-section-heading>
                    <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">See what you've watched, your streaks, and top genres.</p>
                </div>
                <x-action-button variant="primary" :href="route('profile.stats')" class="shrink-0">View stats</x-action-button>
            </div>
        </x-card>

        <x-card padding="roomy">
            <div class="max-w-xl">
                @include('profile.partials.update-notifications-form')
            </div>
        </x-card>

        <x-card padding="roomy">
            <div class="max-w-xl">
                @include('profile.partials.update-recommendations-form')
            </div>
        </x-card>
    @endif

    <x-card padding="roomy">
        <div class="max-w-xl">
            @include('profile.partials.update-password-form')
        </div>
    </x-card>

    <x-card padding="roomy">
        <div class="max-w-xl">
            @include('profile.partials.delete-user-form')
        </div>
    </x-card>
</x-app-layout>
