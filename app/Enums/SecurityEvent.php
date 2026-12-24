<?php

namespace App\Enums;

enum SecurityEvent: string
{
    case LoginSucceeded = 'login_succeeded';
    case LoginFailed = 'login_failed';
    case LoginLockout = 'login_lockout';
    case LoginFromNewDevice = 'login_from_new_device';
    case LoggedOut = 'logged_out';
    case OtherDeviceLoggedOut = 'other_device_logged_out';
    case SessionRevoked = 'session_revoked';

    case PasswordChanged = 'password_changed';
    case PasswordResetRequested = 'password_reset_requested';
    case PasswordReset = 'password_reset';

    case EmailVerified = 'email_verified';

    // A password reset on an account whose address had never been verified:
    // its other sessions, OAuth tokens and passkeys were revoked, because
    // whoever set the account up may not have owned the address. How many
    // tokens and passkeys went is in the metadata. See
    // ReclaimAccountOnPasswordReset.
    case AccountReclaimed = 'account_reclaimed';

    // Single sign-on: an account was connected to its owner's identity at the
    // provider (`how` says by whom: settings, email or created), or
    // disconnected; or a trip to the provider didn't go through, with why under
    // `detail`.
    case SsoConnected = 'sso_connected';
    case SsoDisconnected = 'sso_disconnected';
    case SsoFailed = 'sso_failed';
    // The provider said someone logged out there, and their logins through it
    // ended here too (`sessions` says how many).
    case SsoLoggedOutByProvider = 'sso_logged_out_by_provider';

    case TwoFactorEnabled = 'two_factor_enabled';
    case TwoFactorDisabled = 'two_factor_disabled';
    case TwoFactorChallenged = 'two_factor_challenged';
    case TwoFactorPassed = 'two_factor_passed';
    case TwoFactorFailed = 'two_factor_failed';
    case RecoveryCodeUsed = 'recovery_code_used';

    case CompanySwitched = 'company_switched';
    case CompanyMemberInvited = 'company_member_invited';
    case CompanyInvitationCancelled = 'company_invitation_cancelled';
    case CompanyMemberJoined = 'company_member_joined';
    // Someone single sign-on vouches for asked to join, and the answer: the
    // person let in or turned down is `target_user_id`. The owner chooses which
    // email domains may ask (CompanyJoinDomainChanged).
    case CompanyJoinRequested = 'company_join_requested';
    case CompanyJoinRequestApproved = 'company_join_request_approved';
    case CompanyJoinRequestDeclined = 'company_join_request_declined';
    case CompanyJoinDomainChanged = 'company_join_domain_changed';
    case CompanyMemberRoleChanged = 'company_member_role_changed';
    case CompanyMemberRemoved = 'company_member_removed';
    case RoleCreated = 'role_created';
    case RoleUpdated = 'role_updated';
    case RoleDeleted = 'role_deleted';

    case ApiKeyCreated = 'api_key_created';
    case ApiKeyUpdated = 'api_key_updated';
    case ApiKeyRotated = 'api_key_rotated';
    case ApiKeyRevoked = 'api_key_revoked';

    // A member approved an app on the connect screen (/connect/authorize): a
    // one-time code went to the app's redirect address, and no key exists
    // until the app swaps it. The app's name as it gave it, the host the code
    // went to and the scopes live in the metadata. The key itself is logged as
    // ApiKeyCreated (`via` => connect) when the code is swapped, and as
    // ApiKeyRevoked (`reason` => connect_code_replayed) if the whole exchange
    // is made a second time.
    case ApiConnectApproved = 'api_connect_approved';

    // Someone presented an organization's live connect code with the wrong
    // redirect address or the wrong verifier (`reason` says which). The code
    // is spent and no key was made. Nobody was signed in, so the row has no
    // user: it carries the caller's address, and the app and approver the
    // code belonged to in the metadata.
    case ApiConnectRefused = 'api_connect_refused';

    // Webhook endpoints (Settings → Webhooks, or /api/v1/webhook-endpoints).
    // The metadata names the endpoint by id and host, and says whether the
    // change came from the web app or an API key (`via`, `api_key_id`). Never
    // the secret, and never the full address, which may carry a token.
    // Disabled is LineLedger switching one off after a run of failed
    // deliveries: no user.
    case WebhookEndpointCreated = 'webhook_endpoint_created';
    case WebhookEndpointUpdated = 'webhook_endpoint_updated';
    case WebhookEndpointSecretRotated = 'webhook_endpoint_secret_rotated';
    case WebhookEndpointDeleted = 'webhook_endpoint_deleted';
    case WebhookEndpointDisabled = 'webhook_endpoint_disabled';

    // Company inbound-email integration settings (Settings → Inbox email).
    // Enabling mints an ingest token; rotating invalidates the old forwarding
    // address. Both are admin-only config changes worth an audit trail — the
    // enabled/disabled state and (never the token itself) live in the metadata.
    case InboundEmailSettingChanged = 'inbound_email_setting_changed';
    case InboundEmailTokenRotated = 'inbound_email_token_rotated';

    // An organization's AI master switch was turned off or back on
    // (organization settings → AI features). Off stops every AI feature and
    // refuses MCP connections, so who changed it, and which way, is kept: the
    // old and new values live in the metadata as `from` and `to`.
    case AiFeaturesSettingChanged = 'ai_features_setting_changed';

    // A user revoked an authorized OAuth application (e.g. an MCP client) from
    // their own Settings → Security → Authorized applications screen. The
    // revoked client id + name live in the metadata.
    case McpConnectionRevoked = 'mcp_connection_revoked';

    // An employee changed their own info (address / TD1 claim amounts) through
    // the self-service portal. The actor is a Contact, so user_id is null and
    // the contact id + changed fields live in the metadata.
    case EmployeePortalInfoUpdated = 'employee_portal_info_updated';

    // An employee set or changed their own portal sign-in password through the
    // self-service portal. The actor is a Contact, so user_id is null and the
    // contact id (plus whether this was first-time setup) live in the metadata.
    case EmployeePortalPasswordChanged = 'employee_portal_password_changed';

    // Site admin portal actions. For all of these the actor is a *different*
    // user than the subject, so user_id is the user the action was taken on and
    // the acting admin's email lives in the metadata under `actor`.
    case UserDisabled = 'user_disabled';
    case UserEnabled = 'user_enabled';
    case UserUpdatedByAdmin = 'user_updated_by_admin';

    // A site admin set up, changed or removed the single sign-on provider. What
    // changed is in the metadata, never the client secret.
    case SsoSettingsChanged = 'sso_settings_changed';

    // Company lifecycle: from the site admin portal, from an owner deleting
    // their own organization (CompanyDeleted, with the scheduled purge_at), and
    // from companies:purge-deleted (CompanyPurged, no user, actor "scheduler").
    // The affected company's id/slug/name live in the metadata. For CompanyPurged
    // that metadata is the only surviving record of the company.
    case CompanyDeleted = 'company_deleted';
    case CompanyRestored = 'company_restored';
    case CompanyPurged = 'company_purged';

    /**
     * Whether the event is the platform operator's, not an organization's: its
     * row carries the operator's address, email and reasons, and is shown only
     * in the site-admin portal.
     */
    public function isPlatform(): bool
    {
        return in_array($this, [
            self::UserDisabled, self::UserEnabled, self::UserUpdatedByAdmin, self::SsoSettingsChanged,
            self::CompanyDeleted, self::CompanyRestored, self::CompanyPurged,
        ], true);
    }

    /**
     * Whether the event concerns a person's account rather than anything in an
     * organization (signing in, their password, their two-factor).
     */
    public function isAccount(): bool
    {
        return in_array($this, [
            self::LoginSucceeded, self::LoginFailed, self::LoginLockout, self::LoginFromNewDevice, self::LoggedOut,
            self::OtherDeviceLoggedOut, self::SessionRevoked, self::PasswordChanged, self::PasswordResetRequested,
            self::PasswordReset, self::EmailVerified, self::AccountReclaimed, self::TwoFactorEnabled,
            self::TwoFactorDisabled, self::TwoFactorChallenged, self::TwoFactorPassed, self::TwoFactorFailed,
            self::RecoveryCodeUsed, self::McpConnectionRevoked, self::SsoConnected, self::SsoDisconnected,
            self::SsoFailed, self::SsoLoggedOutByProvider,
        ], true);
    }
}
