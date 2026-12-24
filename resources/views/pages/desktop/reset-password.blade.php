<x-layouts::auth :title="__('Reset password')">
    <div class="flex flex-col gap-6">
        <x-auth-header :title="__('Reset password')" :description="__('Enter the recovery code you saved, then choose a new password')" />

        <form method="POST" action="{{ route('desktop.password.recover') }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="code"
                :label="__('Recovery code')"
                :value="old('code')"
                type="text"
                required
                autofocus
                autocomplete="off"
                spellcheck="false"
                class="font-mono"
                placeholder="XXXX-XXXX-XXXX-XXXX-XXXX"
            />

            <flux:input
                name="password"
                :label="__('New password')"
                type="password"
                required
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <flux:input
                name="password_confirmation"
                :label="__('Confirm password')"
                type="password"
                required
                autocomplete="new-password"
                passwordrules="{{ \Illuminate\Validation\Rules\Password::defaults()->toPasswordRulesString() }}"
                viewable
            />

            <flux:button variant="primary" type="submit" class="w-full" data-test="recover-password-button">
                {{ __('Reset password') }}
            </flux:button>
        </form>

        <flux:text size="sm" class="text-center">
            {{ __('LineLedger runs only on this computer, so nobody can email you a link or reset it for you.') }}
        </flux:text>

        <div class="space-x-1 rtl:space-x-reverse text-center text-sm text-muted-foreground">
            <span>{{ __('Or, return to') }}</span>
            <flux:link :href="route('login')" wire:navigate>{{ __('log in') }}</flux:link>
        </div>
    </div>
</x-layouts::auth>
