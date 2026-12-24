<?php

use App\Enums\SecurityEvent;
use App\Exceptions\Sso\SsoException;
use App\Models\User;
use App\Services\Audit\SecurityLogRecorder;
use App\Services\Sso\OidcClient;
use App\Support\Security\StepUp;
use App\Support\Sso\SsoProvider;
use App\Support\Sso\SsoSettings;
use Flux\Flux;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Site Admin — Single sign-on')] class extends Component {
    public string $issuer = '';

    public string $clientId = '';

    /** Blank keeps the saved secret, so the form never shows it. */
    public string $clientSecret = '';

    public string $label = '';

    public string $scopes = SsoProvider::DEFAULT_SCOPES;

    public string $emailClaim = 'email';

    public string $nameClaim = 'name';

    public bool $trustEmail = false;

    public bool $createAccounts = true;

    public bool $createOrganizations = true;

    public string $groupsClaim = SsoProvider::DEFAULT_GROUPS_CLAIM;

    /** One group or role per line. */
    public string $requiredGroups = '';

    /**
     * What the last connection test found.
     *
     * @var array{ok: bool, message: string, endpoints: array<string, string>}|null
     */
    #[Locked]
    public ?array $test = null;

    public function mount(): void
    {
        $this->authorizeAdmin();

        $saved = SsoSettings::saved();

        if ($saved === null) {
            return;
        }

        $this->issuer = $saved->issuer;
        $this->clientId = $saved->clientId;
        $this->label = $saved->label;
        $this->scopes = $saved->scopes;
        $this->emailClaim = $saved->emailClaim;
        $this->nameClaim = $saved->nameClaim;
        $this->trustEmail = $saved->trustEmail;
        $this->createAccounts = $saved->createAccounts;
        $this->createOrganizations = $saved->createOrganizations;
        $this->groupsClaim = $saved->groupsClaim;
        $this->requiredGroups = implode("\n", $saved->requiredGroups);
    }

    public function save(SecurityLogRecorder $recorder): void
    {
        $this->authorizeAdmin();

        if ($this->stepUpLapsed()) {
            return;
        }

        $this->validate([
            'issuer' => ['required', 'url:http,https', 'max:255'],
            'clientId' => ['required', 'string', 'max:255'],
            'clientSecret' => ['nullable', 'string', 'max:1000'],
            'label' => ['required', 'string', 'max:40'],
            'scopes' => ['required', 'string', 'max:255', 'regex:/(^|\s)openid(\s|$)/'],
            'emailClaim' => ['required', 'string', 'max:100'],
            'nameClaim' => ['required', 'string', 'max:100'],
            'groupsClaim' => ['required', 'string', 'max:100'],
            'requiredGroups' => ['nullable', 'string', 'max:10000'],
        ], [
            'scopes.regex' => __('The scopes must include openid.'),
        ], [
            'groupsClaim' => __('groups claim'),
            'requiredGroups' => __('allowed groups or roles'),
            'issuer' => __('issuer address'),
            'clientId' => __('client ID'),
            'clientSecret' => __('client secret'),
            'label' => __('provider name'),
        ]);

        $groups = $this->groupLines();

        if (count($groups) > 100 || collect($groups)->contains(fn (string $group): bool => mb_strlen($group) > 255)) {
            throw ValidationException::withMessages([
                'requiredGroups' => __('Enter at most 100 groups or roles, each under 256 characters.'),
            ]);
        }

        $saved = SsoSettings::saved();
        $issuer = trim($this->issuer);
        $secret = trim($this->clientSecret);

        if ($secret === '') {
            // The saved secret belongs to the saved provider and is never sent to another.
            $secret = $saved !== null && $saved->issuer === $issuer ? $saved->clientSecret : '';

            if ($secret === '') {
                throw ValidationException::withMessages([
                    'clientSecret' => $saved === null
                        ? __('Enter the client secret.')
                        : __('Enter the client secret again. It isn\'t kept when the issuer address changes or the saved one can\'t be read.'),
                ]);
            }
        }

        $provider = new SsoProvider(
            issuer: $issuer,
            clientId: trim($this->clientId),
            clientSecret: $secret,
            label: trim($this->label),
            scopes: trim((string) preg_replace('/\s+/', ' ', $this->scopes)),
            emailClaim: trim($this->emailClaim),
            nameClaim: trim($this->nameClaim),
            trustEmail: $this->trustEmail,
            createAccounts: $this->createAccounts,
            groupsClaim: trim($this->groupsClaim),
            requiredGroups: $groups,
            createOrganizations: $this->createOrganizations,
        );

        SsoSettings::save($provider);
        $this->requiredGroups = implode("\n", $groups);

        $recorder->record(SecurityEvent::SsoSettingsChanged, auth()->user(), metadata: [
            'action' => 'saved',
            'actor' => auth()->user()?->email,
            'issuer' => $provider->issuer,
            'client_id' => $provider->clientId,
            'secret_changed' => $saved?->clientSecret !== $provider->clientSecret,
            'trust_email' => $provider->trustEmail,
            'create_accounts' => $provider->createAccounts,
            'create_organizations' => $provider->createOrganizations,
            'groups_claim' => $provider->groupsClaim,
            'required_groups' => $provider->requiredGroups,
        ]);

        $this->clientSecret = '';

        Flux::toast(variant: 'success', text: __('Saved. Test the connection, then connect your own account under Settings → Security.'));
    }

    /**
     * Read the provider's discovery document and signing keys. The client ID and
     * secret are only proven by somebody signing in.
     */
    public function testConnection(OidcClient $client): void
    {
        $this->authorizeAdmin();
        $this->validateOnly('issuer', ['issuer' => ['required', 'url:http,https', 'max:255']], attributes: ['issuer' => __('issuer address')]);

        try {
            $metadata = $client->discover(trim($this->issuer), fresh: true);
            $endpoints = array_filter([
                __('Authorization endpoint') => $metadata->authorizationEndpoint,
                __('Token endpoint') => $metadata->tokenEndpoint,
                __('User information endpoint') => $metadata->userinfoEndpoint,
                __('Signing keys') => $metadata->jwksUri,
                __('Logout endpoint') => $metadata->endSessionEndpoint,
            ]);

            $this->test = $client->usableKeyCount($metadata) > 0
                ? ['ok' => true, 'message' => __('The provider answered. To check the client ID and secret too, save and connect your own account under Settings → Security.'), 'endpoints' => $endpoints]
                : ['ok' => false, 'message' => __('The provider answered, but publishes no signing key LineLedger can check. Set it to sign with a key pair (RS256); in Authentik, choose a Signing Key.'), 'endpoints' => $endpoints];
        } catch (SsoException $e) {
            $this->test = ['ok' => false, 'message' => $e->detail, 'endpoints' => []];
        }
    }

    public function forget(SecurityLogRecorder $recorder): void
    {
        $this->authorizeAdmin();

        if ($this->stepUpLapsed()) {
            return;
        }

        SsoSettings::forget();

        $recorder->record(SecurityEvent::SsoSettingsChanged, auth()->user(), metadata: [
            'action' => 'removed',
            'actor' => auth()->user()?->email,
        ]);

        $this->redirectRoute('admin.sso', navigate: true);
    }

    /** Whether a site admin could get in if passwords were refused. */
    public function siteAdminConnected(): bool
    {
        return User::query()
            ->where('site_admin', true)
            ->whereNull('disabled_at')
            ->whereHas('ssoIdentity')
            ->with('ssoIdentity')
            ->get()
            ->contains(fn (User $admin): bool => SsoSettings::identityOf($admin) !== null);
    }

    /** Accounts that could not, or not until their address connects them. */
    public function unconnectedCount(): int
    {
        return User::query()
            ->whereNull('disabled_at')
            ->with('ssoIdentity')
            ->lazyById()
            ->reject(fn (User $user): bool => SsoSettings::identityOf($user) !== null)
            ->count();
    }

    /**
     * The allowed groups as typed, one per line, without blanks or repeats.
     *
     * @return list<string>
     */
    private function groupLines(): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', preg_split('/\R/', $this->requiredGroups) ?: []),
            fn (string $group): bool => $group !== '',
        )));
    }

    /** Livewire updates don't pass the page's own gates, so each action asks. */
    private function authorizeAdmin(): void
    {
        abort_unless(auth()->user()?->site_admin && SsoSettings::enabled(), 404);
    }

    private function stepUpLapsed(): bool
    {
        if (StepUp::isFresh(auth()->user())) {
            return false;
        }

        $this->redirectRoute('admin.sso');

        return true;
    }
}; ?>

<x-pages::admin.layout
    :heading="__('Single sign-on')"
    :subheading="__('Let people log in with your organization\'s identity provider: Microsoft Entra ID, Keycloak, Authentik or any other that speaks OpenID Connect.')"
>
    <div class="space-y-6">
        @if (! SsoSettings::active())
            <flux:callout icon="information-circle" data-test="sso-status-unconfigured">
                <flux:callout.text>{{ __('No provider is set up yet. Register LineLedger as a web application with your provider, using the redirect address below, then enter what it gives you.') }}</flux:callout.text>
            </flux:callout>
        @elseif (SsoSettings::only())
            <flux:callout :variant="$this->siteAdminConnected() ? 'success' : 'warning'" :icon="$this->siteAdminConnected() ? 'check-circle' : 'exclamation-triangle'" data-test="sso-status-only">
                <flux:callout.text>
                    {{ __('Single sign-on is the only way to log in (SSO_ONLY).') }}
                    @unless ($this->siteAdminConnected())
                        {{ __('No site admin has connected their account yet. Connect yours under Settings → Security before you log out, or you won\'t be able to get back in without changing SSO_ONLY on the server.') }}
                    @endunless
                </flux:callout.text>
            </flux:callout>
        @else
            <flux:callout variant="success" icon="check-circle" data-test="sso-status-active">
                <flux:callout.text>{{ __('People can log in with :provider or their password.', ['provider' => SsoSettings::label()]) }}</flux:callout.text>
            </flux:callout>
        @endif

        @if (SsoSettings::active() && ($unconnected = $this->unconnectedCount()) > 0)
            <flux:text data-test="sso-unconnected">
                {{ trans_choice(':count account isn\'t connected yet.|:count accounts aren\'t connected yet.', $unconnected, ['count' => $unconnected]) }}
                {{ __('Each is connected the first time its owner logs in with a verified address, or under Settings → Security. Site admins always connect their own. Have everyone connected before you set SSO_ONLY.') }}
            </flux:text>
        @endif

        <flux:input
            readonly
            copyable
            :label="__('Redirect address')"
            :description="__('Register this with your provider, exactly as it is.')"
            :value="SsoSettings::redirectUri()"
            data-test="sso-redirect-uri"
        />

        <flux:input
            readonly
            copyable
            :label="__('Post-logout redirect address')"
            :description="__('Register this too, so that logging out of LineLedger also logs people out of the provider and brings them back here. In Keycloak, it goes under Valid post logout redirect URIs; in Microsoft Entra ID, add it as another redirect URI.')"
            :value="SsoSettings::postLogoutRedirectUri()"
            data-test="sso-post-logout-uri"
        />

        <flux:input
            readonly
            copyable
            :label="__('Back-channel logout address')"
            :description="__('Register this where the provider offers back-channel logout (Keycloak: Backchannel logout URL, and turn Backchannel logout session required off to log people out of every device), so that logging out there also logs people out of LineLedger. The provider\'s server must be able to reach this address. Microsoft Entra ID doesn\'t offer it.')"
            :value="SsoSettings::backchannelLogoutUri()"
            data-test="sso-backchannel-logout-uri"
        />

        <form wire:submit="save" class="space-y-6">
            <flux:input wire:model="label" :label="__('Provider name')" :description="__('What the log-in button says: Continue with …')" placeholder="Microsoft" data-test="sso-label" />

            <flux:input
                wire:model="issuer"
                :label="__('Issuer address')"
                :description="__('LineLedger reads the provider\'s endpoints from here. For Microsoft Entra ID, use your own tenant\'s: https://login.microsoftonline.com/your-tenant-id/v2.0')"
                placeholder="https://id.example.com/realms/main"
                data-test="sso-issuer"
            />

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="clientId" :label="__('Client ID')" autocomplete="off" data-test="sso-client-id" />
                <flux:input
                    wire:model="clientSecret"
                    :label="__('Client secret')"
                    type="password"
                    viewable
                    autocomplete="new-password"
                    :placeholder="SsoSettings::active() ? __('Leave blank to keep the saved secret') : ''"
                    data-test="sso-client-secret"
                />
            </div>

            <flux:switch
                wire:model="createAccounts"
                :label="__('Create accounts')"
                :description="__('Someone new gets a LineLedger account the first time they log in. They see no organization\'s books until they are invited or a request to join is approved. This works even while registrations are closed.')"
                data-test="sso-create-accounts"
            />

            <flux:switch
                wire:model="createOrganizations"
                :label="__('Anyone may set up organizations')"
                :description="__('Turn this off to let only site admins set up or restore an organization. Everyone else joins one: by invitation, or by asking to join where the owner allows their email domain under Settings → Users and roles.')"
                data-test="sso-create-organizations"
            />

            <flux:switch
                wire:model="trustEmail"
                :label="__('Trust email addresses')"
                :description="__('Connect people to the account with the same email address even when the provider doesn\'t say the address is verified. Microsoft Entra ID never says so, and Authentik doesn\'t by default. Turn this on only if nobody but your own administrators can change an address there: anyone who can would be able to log in as someone else.')"
                data-test="sso-trust-email"
            />

            <div class="space-y-4">
                <flux:textarea
                    wire:model="requiredGroups"
                    rows="3"
                    :label="__('Allowed groups or roles')"
                    :description="__('Only people with at least one of these, one per line and exactly as the provider sends them, may log in with :provider. Leave empty to let in everyone the provider signs in. It is checked at each login, not during one already open, and a LineLedger password still works unless SSO_ONLY is set.', ['provider' => SsoSettings::label()])"
                    data-test="sso-required-groups"
                />
                <flux:input
                    wire:model="groupsClaim"
                    :label="__('Groups claim')"
                    :description="__('The claim that lists them. Keycloak: groups (with the Group Membership mapper), or realm_access.roles once Add to userinfo is on for the realm roles mapper. Microsoft Entra ID: roles, for app roles; its groups claim sends IDs, and leaves them out for someone in more than 200 groups.')"
                    data-test="sso-groups-claim"
                />
            </div>

            <details class="rounded-lg border border-border p-4">
                <summary class="cursor-pointer text-sm font-medium">{{ __('Advanced') }}</summary>
                <div class="mt-4 space-y-4">
                    <flux:input wire:model="scopes" :label="__('Scopes')" data-test="sso-scopes" />
                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="emailClaim" :label="__('Email claim')" data-test="sso-email-claim" />
                        <flux:input wire:model="nameClaim" :label="__('Name claim')" data-test="sso-name-claim" />
                    </div>
                </div>
            </details>

            @if ($test !== null)
                <flux:callout :variant="$test['ok'] ? 'success' : 'danger'" :icon="$test['ok'] ? 'check-circle' : 'exclamation-triangle'" data-test="sso-test-result">
                    <flux:callout.text>{{ $test['message'] }}</flux:callout.text>
                    @if ($test['endpoints'] !== [])
                        <flux:callout.text>
                            <dl class="space-y-1">
                                @foreach ($test['endpoints'] as $name => $url)
                                    <div><dt class="inline font-medium">{{ $name }}:</dt> <dd class="inline break-all">{{ $url }}</dd></div>
                                @endforeach
                            </dl>
                        </flux:callout.text>
                    @endif
                </flux:callout>
            @endif

            <div class="flex flex-wrap items-center gap-3">
                <flux:button type="submit" variant="primary" data-test="sso-save">{{ __('Save') }}</flux:button>
                <flux:button type="button" wire:click="testConnection" data-test="sso-test">{{ __('Test connection') }}</flux:button>
                @if (SsoSettings::saved() !== null)
                    <flux:button type="button" variant="ghost" wire:click="forget"
                        wire:confirm="{{ __('Remove the provider? Nobody can log in with it until it is set up again. People without a password will need to reset theirs.') }}"
                        data-test="sso-forget">
                        {{ __('Remove provider') }}
                    </flux:button>
                @endif
            </div>
        </form>
    </div>
</x-pages::admin.layout>
