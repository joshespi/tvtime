<section>
    <header>
        <x-section-heading>
            {{ __('Profile Information') }}
        </x-section-heading>

        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
            {{ __("Update your account's profile information and email address.") }}
        </p>
    </header>

    <form method="post" action="{{ route('profile.update') }}" class="mt-6 space-y-6">
        @csrf
        @method('patch')

        <div>
            <x-input-label for="name" :value="__('Name')" />
            <x-text-input id="name" name="name" type="text" class="mt-1 block w-full" :value="old('name', $user->name)" required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $user->email)" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />
        </div>

        <div>
            <x-input-label for="timezone" :value="__('Time Zone')" />
            <select id="timezone" name="timezone" class="form-control mt-1 block w-full" required>
                @foreach ($timezones as $timezone)
                    <option value="{{ $timezone }}" @selected(old('timezone', $currentTimezone) === $timezone)>{{ str_replace('_', ' ', $timezone) }}</option>
                @endforeach
            </select>
            <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                {{ __('Decides which day episodes air and when you watched something.') }}
            </p>
            <x-input-error class="mt-2" :messages="$errors->get('timezone')" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            <x-saved-flash status="profile-updated" />
        </div>
    </form>
</section>
