<?php

namespace App\Services\Security;

use App\Actions\Webhooks\PauseWebhookEndpoints;
use App\Enums\Activity;
use App\Enums\DeadlineStatus;
use App\Enums\PermissionAction;
use App\Enums\Section;
use App\Models\ApiConnectCode;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\CompanyInvitation;
use App\Models\Deadline;
use App\Models\DeadlineNotificationSetting;
use App\Models\DeadlineOccurrence;
use App\Models\EmployeePayrollProfile;
use App\Models\ReportEmailSchedule;
use App\Models\SsoSession;
use App\Models\User;
use App\Services\Deadlines\DeadlineAssignees;
use App\Support\Locales;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/**
 * Invalidates a user's active access when they are deprovisioned from a company
 * — removed outright, or downgraded to a lower-privilege role (SOC 2 Common
 * Criteria CC6.2 deprovisioning / CC6.3 role change). Membership and role are
 * already re-checked on every request, so this is defence in depth: it tears
 * down credentials that were minted under the old access level instead of
 * waiting for them to expire.
 */
class AccessRevoker
{
    /**
     * Full deprovisioning: the user has been removed from the company. Drop
     * their sessions (forcing re-authentication, after which the company is
     * simply gone), revoke the company API keys they minted, revoke their
     * OAuth (Passport) tokens so any active MCP connection must re-authorize,
     * pause the webhook endpoints and the report emails they set up here, and
     * stop their "current company" pointing at a company they no longer
     * belong to.
     */
    public function revokeForRemoval(User $user, Company $company): void
    {
        $this->forgetSessions($user);
        // Codes before keys, always: see forgetConnectCodes().
        $this->forgetConnectCodes($user, $company);
        $this->revokeCompanyApiKeys($user, $company);
        $this->pauseWebhookEndpoints($user, $company, fn (): string => __('The person who set this endpoint up is no longer a member of this organization.'));
        $this->revokePassportTokens($user);
        $this->pauseReportSchedules($user, $company, fn (): string => __('The schedule’s owner is no longer a member of this organization.'));
        $this->leaveCurrentCompany($user, $company);

        // A removed member must stop receiving employees' leave requests:
        // clear any designated-approver references (requests fall back to the
        // payroll-section members).
        EmployeePayrollProfile::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('approver_user_id', $user->id)
            ->update(['approver_user_id' => null]);

        $this->unassignDeadlines($user, $company);
        $this->cancelInvitations($user, $company);
    }

    /**
     * Privilege reduction: the user keeps their membership at a lower role.
     * OAuth tokens are re-authorized against live membership and role on every
     * request, so they are left intact; but we drop their sessions so any
     * cached privilege is rebuilt on next login, and revoke the company API
     * keys they hold, whose abilities may now exceed their reduced role. The
     * webhook endpoints they set up are paused for the same reason: an owner
     * (or they, if their role still allows) can turn them back on.
     */
    public function revokeForDowngrade(User $user, Company $company): void
    {
        $this->forgetSessions($user);
        // Codes before keys, always: see forgetConnectCodes().
        $this->forgetConnectCodes($user, $company);
        $this->revokeCompanyApiKeys($user, $company);
        $this->pauseWebhookEndpoints($user, $company, fn (): string => __('The role of the person who set this endpoint up was changed.'));

        // A member who can no longer open Reports must stop emailing them. One
        // who keeps Reports but loses a section a scheduled report needs (e.g.
        // Payroll) is caught when the schedule next runs, which re-checks each
        // report against its owner's live access.
        if (! ($company->sectionEnabled(Section::Reports) && $user->canAccessSection($company, Section::Reports))) {
            $this->pauseReportSchedules($user, $company, fn (): string => __('The schedule’s owner no longer has access to Reports.'));
        }

        // Deadlines go to people who can open and complete them; one who no
        // longer can stops being their assignee (they show as unassigned).
        if (! DeadlineAssignees::canAct($user, $company)) {
            $this->unassignDeadlines($user, $company);
        }

        if (! $user->permissions($company)->allows(Activity::Invitations, PermissionAction::Create)) {
            $this->cancelInvitations($user, $company);
        }
    }

    /**
     * Platform-wide lockout: a site admin has disabled the account. Drop every
     * session, revoke their OAuth (Passport) tokens, and revoke every API key
     * they minted across *all* companies.
     *
     * The API keys matter most here: AuthenticateApiKey resolves a key to a
     * company, never to a user, so no per-request check can notice that the
     * minter was disabled — revoking is the only enforcement on routes/api.php.
     * Re-enabling the account does not bring keys or tokens back; the user signs
     * in again and re-mints them.
     */
    public function revokeForAccountDisabled(User $user): void
    {
        $this->forgetSessions($user);
        $this->revokePassportTokens($user);

        // Codes before keys, always: see forgetConnectCodes().
        $this->forgetConnectCodes($user);

        CompanyApiKey::withoutGlobalScopes()
            ->where('created_by_user_id', $user->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        // An endpoint keeps being sent events with nobody signed in, like a key.
        $this->pauseWebhookEndpoints($user, null, fn (): string => __('The account of the person who set this endpoint up was disabled.'));

        $this->pauseReportSchedules($user, null, fn (): string => __('The schedule’s owner’s account is disabled.'));
        $this->cancelInvitations($user);
    }

    /**
     * The account is being deleted. Everything that acts in its name goes
     * first: the key's creator becomes null with the row, and nothing would
     * limit the key to what its creator may do any more.
     */
    public function revokeForAccountDeleted(User $user): void
    {
        $this->revokeForAccountDisabled($user);
    }

    /**
     * A password reset has just proven, for the first time, who owns the
     * account's email address: it was never verified, so whoever registered
     * the account (or last changed its address) may not have been its owner.
     * The person who followed the reset link is, and gets the account. Take
     * away every other way in that doesn't need the new password: drop every
     * session and the remember-me token, revoke OAuth (Passport) tokens with
     * their refresh tokens and any authorization or device code still pending,
     * delete the passkeys and disconnect single sign-on.
     *
     * Without this, someone could register a person's address before they do,
     * keep a session, passkey or MCP connection open, and share in whatever
     * that person later creates or is invited to once they reclaim the account.
     *
     * Two-factor authentication stays: it signs nobody in without the new
     * password, and clearing it on a reset would let anyone holding the
     * mailbox skip it. API keys stay too: they belong to an organization,
     * never to a person, and revoking them would break the owner's
     * integrations.
     *
     * @return array{passkeys: int, oauth_tokens: int}
     */
    public function revokeForReclaimedAccount(User $user): array
    {
        $this->forgetSessions($user);

        $oauthTokens = $this->revokePassportTokens($user);

        $passkeys = $user->passkeys()->delete();

        // Whoever set the account up may have connected an identity of their own.
        $user->ssoIdentity()->delete();
        $user->unsetRelation('ssoIdentity');

        return ['passkeys' => $passkeys, 'oauth_tokens' => $oauthTokens];
    }

    /**
     * Pause the webhook endpoints a user set up (in the web app or with one of
     * their API keys) — in one company, or in every company when $company is
     * null. An endpoint is a standing feed of what changes in the organization
     * to an address that person chose; it must stop with their access, as
     * their API keys do. The reason shows on the endpoint and in the security
     * log, and whoever turns it back on answers for it from then on.
     *
     * @param  Closure(): string  $reason
     */
    protected function pauseWebhookEndpoints(User $user, ?Company $company, Closure $reason): void
    {
        app(PauseWebhookEndpoints::class)->forUser($user, $company, Locales::storedReason($reason));
    }

    /**
     * Pause the report emails a user scheduled — in one company, or in every
     * company when $company is null — recording why on each schedule. The send
     * job also re-checks the owner before every run; pausing here makes the
     * stop immediate and visible on the schedules list.
     *
     * @param  Closure(): string  $reason
     */
    protected function pauseReportSchedules(User $user, ?Company $company, Closure $reason): void
    {
        ReportEmailSchedule::query()->withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->when($company !== null, fn ($query) => $query->where('company_id', $company?->id))
            ->where('is_active', true)
            ->update(['is_active' => false, 'paused_reason' => Locales::storedReason($reason)]);
    }

    /**
     * Withdraw the invitations the user sent that nobody has accepted: they
     * were offered on authority the user no longer has.
     */
    protected function cancelInvitations(User $user, ?Company $company = null): void
    {
        CompanyInvitation::query()
            ->where('invited_by', $user->id)
            ->whereNull('accepted_at')
            ->when($company !== null, fn ($query) => $query->where('company_id', $company?->id))
            ->delete();
    }

    /**
     * Take the user off the company's deadlines: the series they're assigned
     * and every occurrence still open. Who completed past ones stays on record.
     * Their own deadline email settings there go too.
     */
    protected function unassignDeadlines(User $user, Company $company): void
    {
        Deadline::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('assigned_user_id', $user->id)
            ->update(['assigned_user_id' => null]);

        DeadlineOccurrence::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('assigned_user_id', $user->id)
            ->where('status', DeadlineStatus::Open->value)
            ->update(['assigned_user_id' => null]);

        DeadlineNotificationSetting::query()->withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('user_id', $user->id)
            ->delete();
    }

    /**
     * Point a removed member's "current company" elsewhere — their personal
     * company, else any company they still belong to, else nothing — so pages
     * outside the tenant routes (settings, global search) don't keep resolving
     * a company they were removed from and answer 403.
     */
    protected function leaveCurrentCompany(User $user, Company $company): void
    {
        if ((int) $user->current_company_id !== (int) $company->id) {
            return;
        }

        $fallback = $user->personalCompany() ?? $user->fallbackCompany($company);

        $user->forceFill(['current_company_id' => $fallback?->id])->save();
        $user->unsetRelation('currentCompany');
    }

    protected function forgetSessions(User $user): void
    {
        // Logins through the identity provider end on any session driver:
        // EndEndedSsoSession logs out a browser whose login row is gone.
        SsoSession::query()->where('user_id', $user->id)->delete();

        $driver = config('session.driver');

        if ($driver === 'database') {
            DB::table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)
                ->delete();
        } else {
            // We can only bulk-purge a user's active sessions on the database
            // driver. Log (rather than silently skip) so the gap is visible if
            // the driver is ever switched — deprovisioning is a SOC 2 control
            // and this must not fail closed-then-quiet.
            Log::warning('AccessRevoker could not purge sessions on the current session driver', [
                'user_id' => $user->id,
                'session_driver' => $driver,
            ]);
        }

        // Cycle the remember-me token so a persisted "remember me" cookie can't
        // silently re-establish a session after the ones above are dropped.
        $user->forceFill(['remember_token' => Str::random(60)])->save();
    }

    protected function revokeCompanyApiKeys(User $user, Company $company): void
    {
        CompanyApiKey::withoutGlobalScopes()
            ->where('company_id', $company->id)
            ->where('created_by_user_id', $user->id)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);
    }

    /**
     * Drop the connections the user approved on the connect screen that no app
     * has collected yet (in one company, or everywhere): each would still turn
     * into an API key of theirs. The exchange checks the approver again anyway;
     * this makes the stop immediate. Codes already swapped stay, so a replay
     * can still be noticed, and their keys are revoked with the user's others.
     *
     * This must run BEFORE the user's keys are revoked, never after. An
     * exchange in flight has claimed its code and read the approver as still
     * permitted, but hasn't inserted the key yet, all inside one transaction
     * (ExchangeConnectCode). This delete waits on that claimed row until the
     * exchange commits, so the key revocation that follows sees the new key
     * and revokes it. The other way round, the revocation would run first and
     * find nothing, this delete would then find the code used and leave it,
     * and the exchange would commit a key that nothing revokes.
     */
    protected function forgetConnectCodes(User $user, ?Company $company = null): void
    {
        ApiConnectCode::query()->withoutGlobalScopes()
            ->where('user_id', $user->id)
            ->whereNull('used_at')
            ->when($company !== null, fn ($query) => $query->where('company_id', $company?->id))
            ->delete();
    }

    /**
     * Revoke the user's OAuth access and refresh tokens, and the authorization
     * and device codes no app has exchanged for one yet.
     *
     * @return int how many access tokens were revoked
     */
    protected function revokePassportTokens(User $user): int
    {
        $this->revokePassportCodes($user);

        // Revoke by user_id directly rather than via $user->tokens(), whose
        // relation joins through the OAuth client/provider and would skip any
        // token we can't (or shouldn't need to) resolve a client for. On
        // deprovisioning we want every one of the user's access tokens gone.
        $tokenIds = Passport::tokenModel()::query()
            ->where('user_id', $user->id)
            ->where('revoked', false)
            ->pluck('id');

        $this->revokeTokensById($tokenIds);

        return $tokenIds->count();
    }

    /**
     * Revoke a single authorized application: every active access token the
     * user holds for one OAuth client, plus the refresh tokens paired with
     * them. Backs the self-service "Authorized applications" screen, where a
     * user cuts off one connected app (e.g. an MCP client) without touching
     * their others.
     */
    public function revokePassportTokensForClient(User $user, string $clientId): void
    {
        $this->revokePassportCodes($user, $clientId);

        $tokenIds = Passport::tokenModel()::query()
            ->where('user_id', $user->id)
            ->where('client_id', $clientId)
            ->where('revoked', false)
            ->pluck('id');

        $this->revokeTokensById($tokenIds);
    }

    /**
     * Revoke the codes the user approved that are still waiting to be exchanged
     * for tokens. Run it before the tokens are revoked, so that one exchanged
     * meanwhile has its token revoked with the others.
     */
    protected function revokePassportCodes(User $user, ?string $clientId = null): void
    {
        foreach ([Passport::authCodeModel(), Passport::deviceCodeModel()] as $model) {
            $model::query()
                ->where('user_id', $user->id)
                ->when($clientId !== null, fn ($query) => $query->where('client_id', $clientId))
                ->where('revoked', false)
                ->update(['revoked' => true]);
        }
    }

    /**
     * @param  Collection<int, string>  $tokenIds
     */
    protected function revokeTokensById($tokenIds): void
    {
        if ($tokenIds->isEmpty()) {
            return;
        }

        Passport::tokenModel()::query()
            ->whereIn('id', $tokenIds)
            ->update(['revoked' => true]);

        // Also revoke the refresh tokens paired with those access tokens;
        // otherwise the client could exchange a still-valid refresh token for a
        // fresh access token. (The MCP route re-checks membership on every
        // request, so this is defence in depth.)
        Passport::refreshTokenModel()::query()
            ->whereIn('access_token_id', $tokenIds)
            ->where('revoked', false)
            ->update(['revoked' => true]);
    }
}
