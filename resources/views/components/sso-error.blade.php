{{-- Why single sign-on didn't go through, on the page the person came back to. --}}
@if (session(\App\Http\Controllers\Auth\SsoController::ERROR))
    <flux:callout variant="danger" icon="exclamation-triangle" data-test="sso-error">
        <flux:callout.text>{{ session(\App\Http\Controllers\Auth\SsoController::ERROR) }}</flux:callout.text>
    </flux:callout>
@endif
