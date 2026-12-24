<?php

use App\Actions\Companies\Members\AcceptInvitation;
use App\Models\CompanyInvitation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Where an invited person who belongs to no organization yet lands after
 * signing in or confirming their email (EnsureUserHasCompany,
 * RedirectsToCurrentCompany), so they join instead of being asked to set up an
 * organization of their own. The invitations are the signed-in user's own
 * (User::pendingInvitations(): their verified address), and joining looks the
 * chosen one up among them again before AcceptInvitation re-checks it.
 */
new #[Layout('layouts.onboarding'), Title('Join an organization')] class extends Component {
    public function mount(): void
    {
        if ($this->invitations->isEmpty()) {
            $this->redirectRoute('home', navigate: false);
        }
    }

    /**
     * @return Collection<int, CompanyInvitation>
     */
    #[Computed]
    public function invitations(): Collection
    {
        return Auth::user()->pendingInvitations();
    }

    // Not `join`: Livewire evaluates wire:click as JavaScript, where a bare
    // join(…) resolves to Array.prototype.join and never reaches the server.
    public function joinOrganization(int $invitationId, AcceptInvitation $accept): void
    {
        $user = Auth::user();
        $invitation = $user->pendingInvitations()->firstWhere('id', $invitationId);

        if (! $invitation instanceof CompanyInvitation) {
            unset($this->invitations);
            $this->addError('invitation', __('This invitation is no longer available.'));

            return;
        }

        try {
            $accept->handle($invitation, $user);
        } catch (ValidationException $e) {
            unset($this->invitations);
            $this->addError('invitation', $e->validator->errors()->first('invitation'));

            return;
        }

        $this->redirectRoute('dashboard', ['company' => $invitation->company->slug], navigate: false);
    }
}; ?>

<div class="mx-auto w-full max-w-md">
    <div class="flex flex-col gap-6">
        <div class="text-center">
            <flux:heading size="xl" level="1">{{ __('You’ve been invited') }}</flux:heading>
            <flux:subheading>{{ __('Join the organization that invited you. You don’t need to set up your own.') }}</flux:subheading>
        </div>

        @error('invitation')
            <flux:callout variant="danger" icon="exclamation-triangle" data-test="invitation-error">
                <flux:callout.text>{{ $message }}</flux:callout.text>
            </flux:callout>
        @enderror

        @foreach ($this->invitations as $invitation)
            <div class="flex flex-col gap-4 rounded-lg border border-border bg-card p-4" wire:key="invitation-{{ $invitation->id }}" data-test="pending-invitation">
                <div>
                    <flux:heading size="lg">{{ $invitation->company->name }}</flux:heading>
                    <flux:text class="mt-1">{{ $invitation->headline() }}</flux:text>
                </div>

                <flux:button
                    variant="primary"
                    class="w-full"
                    wire:click="joinOrganization({{ $invitation->id }})"
                    data-test="join-invitation"
                >
                    {{ __('Join :companyName', ['companyName' => $invitation->company->name]) }}
                </flux:button>
            </div>
        @endforeach

        <div class="flex flex-col items-center gap-3 text-sm">
            @can('create', \App\Models\Company::class)
                <flux:link :href="route('welcome.create-company', ['new' => 1])" data-test="set-up-new-organization">
                    {{ __('Set up a new organization instead') }}
                </flux:link>
            @endcan

            <flux:text class="text-muted-foreground">{{ __('Signed in as :email.', ['email' => auth()->user()->email]) }}</flux:text>

            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <flux:button variant="ghost" size="sm" type="submit" class="cursor-pointer" data-test="logout-button">
                    {{ __('Log out') }}
                </flux:button>
            </form>
        </div>
    </div>
</div>
