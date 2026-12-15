<?php

namespace App\Models;

use App\Concerns\HasCompanies;
use App\Enums\CalculatorMode;
use App\Services\Security\AccessRevoker;
use App\Support\Locales;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

// `site_admin` (privilege flag), `current_company_id` (tenant pointer) and the
// `disabled_*` lockout columns are deliberately NOT mass-assignable — they are
// set via forceFill in the few server-controlled spots (CreateNewUser,
// switchCompany, the site admin portal) so a stray update($validated) can never
// escalate a user, move them between tenants, or unlock a disabled account.
#[Fillable(['name', 'email', 'password', 'calculator_mode', 'locale', 'show_daily_insights', 'escape_goes_back'])]
#[Hidden(['password', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasCompanies, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The model's default attribute values.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'calculator_mode' => CalculatorMode::Standard->value,
        'show_daily_insights' => true,
        'escape_goes_back' => true,
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'calculator_mode' => CalculatorMode::class,
            'show_daily_insights' => 'boolean',
            'escape_goes_back' => 'boolean',
            'site_admin' => 'boolean',
            'disabled_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // However an account goes, what it minted goes first: an API key
        // outlives its creator otherwise, with nobody's permissions to cap it.
        static::deleting(function (User $user): void {
            app(AccessRevoker::class)->revokeForAccountDeleted($user);
        });
    }

    /**
     * Mark the address verified, only if it is still the one this instance was
     * loaded with: the link proved that address, and a change saved meanwhile
     * must not inherit the proof.
     */
    public function markEmailAsVerified(): bool
    {
        $now = $this->freshTimestamp();

        $updated = static::query()
            ->whereKey($this->getKey())
            ->where('email', $this->getRawOriginal('email'))
            ->update(['email_verified_at' => $now]);

        if ($updated === 0) {
            return false;
        }

        $this->forceFill(['email_verified_at' => $now])->syncOriginalAttribute('email_verified_at');

        return true;
    }

    /**
     * A new address is always written together with its verification state.
     * Saving only the changed column would leave a verification another
     * request recorded for the old address standing for the new one.
     *
     * @return array<string, mixed>
     */
    protected function getDirtyForUpdate(): array
    {
        $dirty = parent::getDirtyForUpdate();

        if (array_key_exists('email', $dirty) && ! array_key_exists('email_verified_at', $dirty)) {
            $dirty['email_verified_at'] = $this->attributes['email_verified_at'] ?? null;
        }

        return $dirty;
    }

    /**
     * Whether a site admin has locked this account out of the platform.
     *
     * Enforced by the EnsureUserIsActive middleware (existing sessions) and the
     * EnsureUserIsNotDisabled login-pipeline step (new sign-ins).
     */
    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /**
     * Whether the account has a LineLedger password. One created by single
     * sign-on has none until its owner sets one with a password reset.
     */
    public function hasPassword(): bool
    {
        return filled($this->password);
    }

    /**
     * Who the user is at the installation's identity provider (single sign-on).
     *
     * @return HasOne<UserIdentity, $this>
     */
    public function ssoIdentity(): HasOne
    {
        return $this->hasOne(UserIdentity::class);
    }

    /**
     * The user's legal-document acceptances (one row per accepted version).
     *
     * @return HasMany<LegalAcceptance, $this>
     */
    public function legalAcceptances(): HasMany
    {
        return $this->hasMany(LegalAcceptance::class);
    }

    /**
     * Devices the user marked "trusted" on the two-factor challenge so future
     * logins skip the 2FA prompt until each row expires.
     *
     * @return HasMany<TwoFactorRememberedDevice, $this>
     */
    public function twoFactorRememberedDevices(): HasMany
    {
        return $this->hasMany(TwoFactorRememberedDevice::class);
    }

    /**
     * Devices this user has logged in from (new-device detection).
     *
     * @return HasMany<LoginDevice, $this>
     */
    public function loginDevices(): HasMany
    {
        return $this->hasMany(LoginDevice::class);
    }

    /**
     * Support tickets this user has opened.
     *
     * @return HasMany<SupportTicket, $this>
     */
    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    /**
     * Number of unread Site Admin replies across this user's tickets — the count
     * shown as the "(1)" badge in the user menu.
     */
    public function unreadSupportRepliesCount(): int
    {
        return SupportTicketMessage::query()
            ->where('from_admin', true)
            ->whereNull('read_at')
            ->whereHas('ticket', fn ($q) => $q->where('user_id', $this->getKey()))
            ->count();
    }

    /**
     * Get the user's initials
     */
    public function initials(): string
    {
        return Str::of($this->name)
            ->explode(' ')
            ->take(2)
            ->map(fn ($word) => Str::substr($word, 0, 1))
            ->implode('');
    }

    /**
     * The language Laravel renders this user's notifications in: their interface
     * language, or the app default when they haven't picked one.
     */
    public function preferredLocale(): string
    {
        return Locales::isSupported($this->locale)
            ? $this->locale
            : Locales::canonicalize((string) config('app.default_locale', 'en'));
    }
}
