<?php

use App\Actions\Companies\Members\AcceptInvitation;
use App\Models\CompanyInvitation;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The Accept invitation link in the invitation email. A good invitation joins
 * the organization and opens its dashboard. One that can't be used says why and
 * what to do next here, rather than redirecting to a page that hides the reason
 * (for someone with no organization yet, that was the new-organization wizard).
 */
new #[Layout('layouts.onboarding'), Title('Accept invitation')] class extends Component {
    public CompanyInvitation $invitation;

    public function mount(CompanyInvitation $invitation): void
    {
        $this->invitation = $invitation;

        $this->acceptInvitation();
    }

    public function acceptInvitation(): void
    {
        $user = Auth::user();
        $company = $this->invitation->company;

        // Following the link again after joining opens the organization.
        if ($this->invitation->isAccepted() && $company !== null && $user->belongsToCompany($company)) {
            $user->switchCompany($company);
            $this->redirectRoute('dashboard', ['company' => $company->slug]);

            return;
        }

        try {
            app(AcceptInvitation::class)->handle($this->invitation, $user);
        } catch (ValidationException $e) {
            $this->addError('invitation', $e->validator->errors()->first('invitation'));

            return;
        }

        $this->redirectRoute('dashboard');
    }

    /**
     * What the person can do about an invitation that can't be used, if there
     * is anything.
     */
    #[Computed]
    public function nextStep(): ?string
    {
        if ($this->invitation->isAccepted() || $this->invitation->isExpired()) {
            return __('Ask the person who invited you to send a new invitation.');
        }

        $email = (string) Auth::user()->email;

        if (Str::lower($this->invitation->email) !== Str::lower($email)) {
            return __('You’re signed in as :email. Log out, then log in or create an account with the address the invitation was sent to.', ['email' => $email]);
        }

        return null;
    }
}; ?>

<div class="mx-auto w-full max-w-md">
    @error('invitation')
        <div class="flex flex-col gap-6" data-test="invitation-problem">
            <div class="text-center">
                <flux:heading size="xl" level="1">{{ __('This invitation can’t be used') }}</flux:heading>
            </div>

            <flux:callout variant="warning" icon="exclamation-triangle">
                <flux:callout.text>{{ $message }}</flux:callout.text>
                @if ($this->nextStep !== null)
                    <flux:callout.text>{{ $this->nextStep }}</flux:callout.text>
                @endif
            </flux:callout>

            <div class="flex flex-col items-center gap-3">
                <flux:button variant="primary" class="w-full" :href="route('home')" data-test="invitation-continue">
                    {{ __('Continue') }}
                </flux:button>

                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <flux:button variant="ghost" size="sm" type="submit" class="cursor-pointer" data-test="logout-button">
                        {{ __('Log out') }}
                    </flux:button>
                </form>
            </div>
        </div>
    @enderror
</div>
