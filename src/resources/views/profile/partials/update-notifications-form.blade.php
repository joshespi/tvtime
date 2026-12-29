<section>
    <header>
        <x-section-heading>
            {{ __('Notifications') }}
        </x-section-heading>

        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __("Hear about new episodes of shows you're tracking and releases of movies on your watchlist.") }}
        </p>
    </header>

    <form method="POST" action="{{ route('profile.notifications') }}" class="mt-4">
        @csrf
        @method('PATCH')

        <fieldset>
            <legend class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('For your account') }}</legend>

            <div class="mt-2 flex flex-col items-start gap-2">
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <x-checkbox name="email_alerts_enabled" value="1" :checked="$user->email_alerts_enabled"
                                onchange="this.form.submit()" />
                    {{ __('Email alerts') }}
                </label>
                <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-200">
                    <x-checkbox name="push_alerts_enabled" value="1" :checked="$user->push_alerts_enabled"
                                onchange="this.form.submit()" />
                    {{ __('Push alerts, on every device where you have turned them on') }}
                </label>
            </div>
        </fieldset>

        <x-saved-flash status="notifications-updated" class="mt-2" />
    </form>

    <h3 class="mt-6 text-sm font-medium text-gray-900 dark:text-gray-100">{{ __('On this device') }}</h3>

    @if (! config('webpush.vapid.public_key'))
        <p class="mt-2 text-sm text-gray-500 dark:text-gray-400">{{ __('Push notifications are not configured on this server.') }}</p>
    @else
    <div class="mt-2"
         x-data="pushNotifications(@js(config('webpush.vapid.public_key')), @js(route('push-subscriptions.store')), @js(route('push-subscriptions.destroy')))">
        <template x-if="!supported">
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ __('Not supported in this browser. On iPhone/iPad, add this app to your Home Screen first (Safari share menu → Add to Home Screen), then try again from there.') }}
            </p>
        </template>

        <template x-if="supported">
            <div class="flex items-center gap-4">
                <button type="button" @click="toggle()" :disabled="loading"
                        class="{{ \App\Support\ButtonStyle::base() }}"
                        :class="subscribed ? @js(\App\Support\ButtonStyle::variant('secondary')) : @js(\App\Support\ButtonStyle::variant('primary'))">
                    <span x-show="!loading" x-text="subscribed ? 'Turn off push on this device' : 'Turn on push on this device'"></span>
                    <span x-show="loading">Working&hellip;</span>
                </button>
                <p x-show="error" x-text="error" class="text-sm text-red-600 dark:text-red-400"></p>
            </div>
        </template>
    </div>
    @endif
</section>
