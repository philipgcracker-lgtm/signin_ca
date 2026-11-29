<section>
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Profile Information') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __("Update your account's profile information and email address.") }}
        </p>
    </header>

    <form method="post" action="{{ route('profile.update') }}" class="mt-6 space-y-6">
        @csrf
        @method('patch')

        <div>
            <x-input-label for="full_name" :value="__('Name')" />
            <x-text-input id="full_name" name="full_name" type="text" class="mt-1 block w-full" :value="old('full_name', $user->full_name)" required autofocus autocomplete="name" />
            <x-input-error class="mt-2" :messages="$errors->get('full_name')" />
        </div>

        <div>
            <x-input-label for="email" :value="__('Email')" />
            <x-text-input id="email" name="email" type="email" class="mt-1 block w-full" :value="old('email', $user->email)" required autocomplete="username" />
            <x-input-error class="mt-2" :messages="$errors->get('email')" />
        </div>

        <div>
            <x-input-label for="brokerage_name" :value="__('Brokerage')" />
            <x-text-input id="brokerage_name" name="brokerage_name" type="text" class="mt-1 block w-full" :value="old('brokerage_name', $user->brokerage_name)" required autocomplete="organization" />
            <x-input-error class="mt-2" :messages="$errors->get('brokerage_name')" />
        </div>

        <div>
            <x-input-label for="brokerage_address" :value="__('Brokerage mailing address')" />
            <x-text-input id="brokerage_address" name="brokerage_address" type="text" class="mt-1 block w-full" :value="old('brokerage_address', $user->brokerage_address)" required autocomplete="street-address" placeholder="123 Main St, Welland, ON L3C 1A1" />
            <x-input-error class="mt-2" :messages="$errors->get('brokerage_address')" />
        </div>

        <div>
            <x-input-label for="phone" :value="__('Phone')" />
            <x-text-input id="phone" name="phone" type="tel" class="mt-1 block w-full" :value="old('phone', $user->phone)" required autocomplete="tel" />
            <p class="mt-1 text-sm text-gray-500">{{ __('Canadian anti-spam law requires every text to identify who sent it and how to reach them. Your name, brokerage, address and phone go on the check-in consent wording, and your name, brokerage and phone are in the text itself.') }}</p>
            <x-input-error class="mt-2" :messages="$errors->get('phone')" />
        </div>

        <div>
            <x-input-label for="google_review_url" :value="__('Google review link (optional)')" />
            <x-text-input id="google_review_url" name="google_review_url" type="url" class="mt-1 block w-full" :value="old('google_review_url', $user->google_review_url)" placeholder="https://g.page/r/..." />
            <p class="mt-1 text-sm text-gray-500">{{ __('Shown to every visitor after they send feedback, whatever they rated. Must start with https://') }}</p>
            <x-input-error class="mt-2" :messages="$errors->get('google_review_url')" />
        </div>

        <div class="flex items-center gap-4">
            <x-primary-button>{{ __('Save') }}</x-primary-button>

            @if (session('status') === 'profile-updated')
                <p
                    x-data="{ show: true }"
                    x-show="show"
                    x-transition
                    x-init="setTimeout(() => show = false, 2000)"
                    class="text-sm text-gray-600"
                >{{ __('Saved.') }}</p>
            @endif
        </div>
    </form>
</section>
