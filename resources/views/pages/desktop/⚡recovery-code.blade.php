<?php

use App\Support\Desktop\RecoveryCodes;
use App\Support\Security\IdentityConfirmation;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.onboarding'), Title('Your recovery code')] class extends Component {
    /** Made for this visit. It counts once the person says they have saved it. */
    #[Locked]
    public string $code = '';

    /** They have one already, so an open window alone mustn't be enough to replace it. */
    #[Locked]
    public bool $replaces = false;

    public bool $saved = false;

    public string $password = '';

    public function mount(): void
    {
        $this->code = RecoveryCodes::generate();
        $this->replaces = RecoveryCodes::existsFor(Auth::user());
    }

    public function save(): void
    {
        $this->validate(['saved' => ['accepted']], ['saved.accepted' => __('Save the code somewhere safe first, then tick the box.')]);

        // Asked again here: the code may have been made in another window since.
        if (RecoveryCodes::existsFor(Auth::user()) && ! IdentityConfirmation::passes(Auth::user(), $this->password)) {
            $this->replaces = true;
            $this->addError('password', IdentityConfirmation::refusal(Auth::user()));

            return;
        }

        RecoveryCodes::save(Auth::user(), $this->code);

        $this->replaces ? $this->redirect(route('security.edit')) : $this->redirectIntended(route('home'));
    }
}; ?>

<div class="mx-auto w-full max-w-md">
    <div class="flex flex-col gap-6">
        <div class="text-center">
            <flux:heading size="xl">{{ __('Save your recovery code') }}</flux:heading>
            <flux:subheading>{{ __('If you forget your password, this code is the only way to reset it.') }}</flux:subheading>
        </div>

        <div
            class="space-y-4 rounded-lg border border-border p-4"
            x-data="{
                result: '',
                async copy() {
                    try {
                        await navigator.clipboard.writeText(@js($code));
                        this.result = 'copied';
                    } catch (e) {
                        window.getSelection().selectAllChildren(this.$refs.code);
                        this.result = 'selected';
                    }
                    setTimeout(() => this.result = '', 4000);
                },
                download() {
                    const link = document.createElement('a');
                    link.href = URL.createObjectURL(new Blob([@js(__('LineLedger recovery code for :email', ['email' => auth()->user()->email])."\n\n".$code."\n")], { type: 'text/plain' }));
                    link.download = 'lineledger-recovery-code.txt';
                    link.click();
                    URL.revokeObjectURL(link.href);
                },
            }"
        >
            <p x-ref="code" class="text-center font-mono text-lg font-medium tracking-wide select-all" data-test="recovery-code">{{ $code }}</p>

            <div class="flex flex-wrap items-center justify-center gap-3">
                <flux:button size="sm" icon="clipboard-document" x-on:click="copy()">{{ __('Copy') }}</flux:button>
                <flux:button size="sm" icon="arrow-down-tray" x-on:click="download()">{{ __('Save as a file') }}</flux:button>
            </div>
            <p role="status" class="text-center text-sm text-muted-foreground empty:hidden" x-text="{ copied: @js(__('Copied')), selected: @js(__('Selected. Copy it with your keyboard.')) }[result] ?? ''"></p>
        </div>

        <flux:text size="sm">
            {{ __('Keep it in a password manager, or print it and keep it away from this computer. It works once, and then you get a new one.') }}
        </flux:text>

        <form wire:submit="save" class="flex flex-col gap-6">
            @if ($replaces)
                <flux:text size="sm">{{ __('Your old code stops working when you save this one.') }}</flux:text>
                <flux:input wire:model="password" type="password" :label="__('Password')" required autocomplete="current-password" viewable />
            @endif

            <div>
                <flux:field variant="inline">
                    <flux:checkbox wire:model="saved" data-test="recovery-code-saved" />
                    <flux:label class="!mb-0 text-sm">{{ __('I have saved this code somewhere safe.') }}</flux:label>
                </flux:field>
                <flux:error name="saved" />
            </div>

            <flux:button variant="primary" type="submit" class="w-full" data-test="recovery-code-continue">{{ __('Continue') }}</flux:button>
        </form>

        @if ($replaces)
            <flux:button variant="ghost" size="sm" :href="route('security.edit')" class="self-center">{{ __('Cancel') }}</flux:button>
        @else
            <form method="POST" action="{{ route('logout') }}" class="text-center">
                @csrf
                <flux:button type="submit" variant="ghost" size="sm">{{ __('Log out') }}</flux:button>
            </form>
        @endif
    </div>
</div>
