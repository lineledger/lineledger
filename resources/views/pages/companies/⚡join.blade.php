<?php

use App\Actions\Companies\Joining\RequestToJoin;
use App\Models\Company;
use App\Models\CompanyJoinRequest;
use App\Support\Sso\JoinableCompanies;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Where someone who belongs to no organization and has no invitation lands when
 * they may ask to join one (User::companylessLandingRoute()): they ask, then
 * wait here for the answer. It is also where someone who may neither join nor
 * set one up is told whom to ask. Asking looks the organization up again among
 * those they may join (RequestToJoin).
 */
new #[Layout('layouts.onboarding'), Title('Join an organization')] class extends Component {
    public function mount(): void
    {
        $user = Auth::user();

        if ($user->companies()->exists() || ($this->companies->isEmpty() && $user->can('create', Company::class))) {
            $this->redirectRoute('home', navigate: false);
        }
    }

    /**
     * @return Collection<int, Company>
     */
    #[Computed]
    public function companies(): Collection
    {
        return JoinableCompanies::for(Auth::user());
    }

    /**
     * What they have asked for, by organization.
     *
     * @return Collection<int, CompanyJoinRequest>
     */
    #[Computed]
    public function requests(): Collection
    {
        return CompanyJoinRequest::query()->where('user_id', Auth::id())->get()->keyBy('company_id')->toBase();
    }

    public function askToJoin(int $companyId, RequestToJoin $ask): void
    {
        try {
            $ask->handle(Auth::user(), $companyId);
        } catch (ValidationException $e) {
            $this->addError('join', $e->validator->errors()->first('join'));
        }

        unset($this->companies, $this->requests);
    }

    public function withdraw(int $companyId): void
    {
        CompanyJoinRequest::query()->pending()->where('user_id', Auth::id())->where('company_id', $companyId)->delete();

        unset($this->requests);
    }

    /** Polled while they wait: once they're in, open the organization. */
    public function checkAnswer(): void
    {
        if (Auth::user()->companies()->exists()) {
            $this->redirectRoute('home', navigate: false);
        }
    }
}; ?>

@php
    $waiting = $this->companies->contains(fn (Company $company): bool => $this->requests->has($company->id) && ! $this->requests[$company->id]->isDeclined());
@endphp

<div class="mx-auto w-full max-w-md" @if ($waiting) wire:poll.30s="checkAnswer" @endif>
    <div class="flex flex-col gap-6">
        @if ($this->companies->isEmpty())
            <div class="text-center" data-test="nothing-to-join">
                <flux:heading size="xl" level="1">{{ __('You don’t belong to an organization yet') }}</flux:heading>
                <flux:subheading>{{ __('Ask your administrator to invite you to one.') }}</flux:subheading>
            </div>
        @else
            <div class="text-center">
                <flux:heading size="xl" level="1">{{ __('Join your organization') }}</flux:heading>
                <flux:subheading>{{ __('These organizations accept people with your email address. Someone there has to approve your request before you can see anything.') }}</flux:subheading>
            </div>
        @endif

        @error('join')
            <flux:callout variant="danger" icon="exclamation-triangle" data-test="join-error">
                <flux:callout.text>{{ $message }}</flux:callout.text>
            </flux:callout>
        @enderror

        @foreach ($this->companies as $company)
            @php $request = $this->requests->get($company->id); @endphp
            <div class="flex flex-col gap-4 rounded-lg border border-border bg-card p-4" wire:key="company-{{ $company->id }}" data-test="joinable-company">
                <flux:heading size="lg">{{ $company->name }}</flux:heading>

                @if ($request === null)
                    <flux:button variant="primary" class="w-full" wire:click="askToJoin({{ $company->id }})" data-test="ask-to-join">
                        {{ __('Ask to join') }}
                    </flux:button>
                @elseif ($request->isDeclined())
                    <flux:text data-test="join-declined">{{ __('Your request was declined. Ask the organization to invite you.') }}</flux:text>
                @else
                    <div class="flex items-center justify-between gap-4">
                        <flux:badge color="amber" data-test="join-pending">{{ __('Waiting for approval') }}</flux:badge>
                        <flux:button variant="ghost" size="sm" wire:click="withdraw({{ $company->id }})" data-test="withdraw-request">
                            {{ __('Withdraw request') }}
                        </flux:button>
                    </div>
                @endif
            </div>
        @endforeach

        <div class="flex flex-col items-center gap-3 text-sm">
            @can('create', Company::class)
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
