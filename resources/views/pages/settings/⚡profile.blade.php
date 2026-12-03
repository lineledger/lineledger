<?php

use App\Concerns\ProfileValidationRules;
/* @chisel-email-verification */
use App\Support\Security\EmailVerification;
use Illuminate\Contracts\Auth\MustVerifyEmail;
/* @end-chisel-email-verification */
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Session;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Profile settings')] class extends Component {
    use ProfileValidationRules;

    public string $name = '';
    public string $email = '';
    public string $locale = '';

    /**
     * Mount the component.
     */
    public function mount(): void
    {
        $this->name = Auth::user()->name;
        $this->email = Auth::user()->email;
        $this->locale = Auth::user()->locale ?? '';
    }

    /**
     * Update the profile information for the currently authenticated user.
     */
    public function updateProfileInformation(): void
    {
        $user = Auth::user();

        $validated = $this->validate($this->profileRules($user->id));
        $validated['locale'] = filled($validated['locale'] ?? null) ? $validated['locale'] : null;

        $user->fill($validated);

        if ($user->isDirty('email')) {
            $this->throttleMail('profile-email-change', 'email', 5, 86400);

            $user->email_verified_at = null;
        }

        $user->save();

        Flux::toast(variant: 'success', text: __('Profile updated.'));
    }

    /* @chisel-email-verification */
    /**
     * Send an email verification notification to the current user.
     */
    public function resendVerificationNotification(): void
    {
        $user = Auth::user();

        if ($user->hasVerifiedEmail()) {
            $this->redirectIntended(default: route('dashboard', absolute: false));

            return;
        }

        $this->throttleMail('profile-verification', 'email', 5, 3600);

        $user->sendEmailVerificationNotification();

        Session::flash('status', 'verification-link-sent');
    }

    /**
     * Limit what makes this site write to an address nobody has confirmed, per
     * account and per network address.
     */
    private function throttleMail(string $name, string $field, int $attempts, int $decaySeconds): void
    {
        $keys = [
            $name.':user:'.Auth::id() => $attempts,
            $name.':ip:'.request()->ip() => $attempts * 4,
        ];

        foreach ($keys as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                throw ValidationException::withMessages([
                    $field => __('Too many attempts. Please try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]),
                ]);
            }
        }

        foreach (array_keys($keys) as $key) {
            RateLimiter::increment($key, $decaySeconds);
        }
    }

    /**
     * Whether to ask the user to verify. Not while verification is optional
     * (REQUIRE_EMAIL_VERIFICATION=false): nothing waits on it, and the server
     * may have no mail to send the link with.
     */
    #[Computed]
    public function hasUnverifiedEmail(): bool
    {
        return EmailVerification::required()
            && Auth::user() instanceof MustVerifyEmail
            && ! Auth::user()->hasVerifiedEmail();
    }

    /**
     * While verification is required, an account must verify before it can
     * delete itself. While it's optional nobody verifies, so everyone can.
     */
    #[Computed]
    public function showDeleteUser(): bool
    {
        return ! EmailVerification::required()
            || ! Auth::user() instanceof MustVerifyEmail
            || Auth::user()->hasVerifiedEmail();
    }
    /* @end-chisel-email-verification */
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Profile settings') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Profile')" :subheading="__('Update your name, email address, and language')">
        <form wire:submit="updateProfileInformation" class="my-6 w-full space-y-6">
            <flux:input wire:model="name" :label="__('Name')" type="text" required autofocus autocomplete="name" />

            <div>
                <flux:input wire:model="email" :label="__('Email')" type="email" required autocomplete="email" />

                {{-- @chisel-email-verification --}}
                @if ($this->hasUnverifiedEmail)
                    <div>
                        <flux:text class="mt-4">
                            {{ __('Your email address is unverified.') }}

                            <flux:link class="text-sm cursor-pointer" wire:click.prevent="resendVerificationNotification">
                                {{ __('Click here to re-send the verification email.') }}
                            </flux:link>
                        </flux:text>

                        @if (session('status') === 'verification-link-sent')
                            <flux:text class="mt-2 font-medium !dark:text-green-400 !text-green-600">
                                {{ __('A new verification link has been sent to your email address.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
                {{-- @end-chisel-email-verification --}}
            </div>

            <flux:select
                wire:model="locale"
                :label="__('Interface language')"
                :description="__('The language of the staff app. Invoices sent to customers use each customer\'s document language.')"
                data-test="profile-locale-select"
            >
                <flux:select.option value="">{{ __('Default (:locale)', ['locale' => \App\Support\Locales::label(config('app.default_locale'))]) }}</flux:select.option>
                @foreach (\App\Support\Locales::options() as $code => $label)
                    <flux:select.option :value="$code">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>

            <div class="flex items-center gap-4">
                <div class="flex items-center justify-end">
                    <flux:button variant="primary" type="submit" class="w-full" data-test="update-profile-button">
                        {{ __('Save') }}
                    </flux:button>
                </div>

            </div>
        </form>

        {{-- @chisel-email-verification --}}
        @if ($this->showDeleteUser)
        {{-- @end-chisel-email-verification --}}
            <livewire:pages::settings.delete-user-form />
        {{-- @chisel-email-verification --}}
        @endif
        {{-- @end-chisel-email-verification --}}
    </x-pages::settings.layout>
</section>
