<?php

namespace App\Models;

use App\Concerns\GeneratesUniqueCompanySlugs;
use App\Enums\AccountSubtype;
use App\Enums\CompanyRole;
use App\Enums\ContributionMethod;
use App\Enums\CostingMethod;
use App\Enums\Country;
use App\Enums\DentalBenefitsCode;
use App\Enums\Industry;
use App\Enums\JurisdictionCapability;
use App\Enums\LegalStructure;
use App\Enums\MoneyFormat;
use App\Enums\OrganizationType;
use App\Enums\PaperSize;
use App\Enums\PeriodLockMode;
use App\Enums\RemittanceFrequency;
use App\Enums\ScheduledWork;
use App\Enums\Section;
use App\Services\Posting\PeriodLockOverride;
use App\Services\Restore\CopiedSchedules;
use App\Support\Currency;
use App\Support\Desktop\Desktop;
use App\Support\Jurisdiction\JurisdictionProfile;
use App\Support\Locales;
use App\Support\Payroll\PayrollAccountNumber;
use App\Support\SiteSettings;
use App\Support\Storage\StorageDisks;
use App\Support\Tax\FilingProfile;
use App\Support\Tax\ProvincialSalesTax;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Database\Factories\CompanyFactory;
use DomainException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Larastan cannot infer casts() on a model this large, so the attributes
 * whose mis-inference (string) breaks call sites are annotated explicitly.
 *
 * @property OrganizationType|null $organization_type
 * @property PeriodLockMode|null $lock_mode
 * @property CostingMethod|null $costing_method
 * @property array<string, mixed>|null $settings
 * @property list<string>|null $additional_emails
 * @property string|null $inbound_email_token
 * @property bool $inbound_email_enabled
 * @property DentalBenefitsCode|null $payroll_dental_benefits_code
 * @property Carbon|null $purge_at
 */
#[Fillable([
    'name',
    'slug',
    'is_personal',
    'industry',
    'organization_type',
    'legal_structure',
    'charity_registration_number',
    'contribution_method',
    'setup_completed_at',
    'legal_name',
    'currency_code',
    'multicurrency_enabled',
    'exchange_gain_loss_account_id',
    'unrealized_gain_loss_account_id',
    'fiscal_year_start_month',
    'timezone',
    'locale',
    'paper_size',
    'money_format',
    'auto_apply_customer_credits',
    'warn_duplicate_bill_no',
    'cheque_offset_x',
    'cheque_offset_y',
    'require_two_factor',
    'costing_method',
    'default_inventory_asset_account_id',
    'default_cogs_account_id',
    'lock_date',
    'lock_mode',
    'tax_number',
    'company_registration_number',
    'phone',
    'website',
    'email',
    'additional_emails',
    'address_line1',
    'address_line2',
    'address_city',
    'address_region',
    'address_postal_code',
    'address_country',
    'settings',
    'logo_path',
    'document_logo_path',
    'document_logo_max_height',
    'brand_name',
    'brand_initials',
    'brand_text_color',
    'brand_background_color',
    'features_employees',
    'features_payroll',
    'qhsf_rate_bp',
    'cnesst_rate_bp',
    'wsdrf_applicable',
    'payroll_standard_annual_hours',
    'payroll_overtime_weekly_threshold_hours',
    'payroll_banked_overtime_liability',
    'portal_team_calendar',
    'payroll_business_number',
    'payroll_rp_account',
    'payroll_dental_benefits_code',
    'payroll_cra_rep_id',
    'payroll_rq_identification_number',
    'payroll_rq_file_number',
    'payroll_contact_name',
    'payroll_contact_email',
    'payroll_contact_phone',
    'payroll_work_location',
    'payroll_federally_regulated',
    'payroll_remittance_frequency',
    'features_inventory',
    'features_fixed_assets',
    'features_estimates',
    'features_sales_orders',
    'features_purchase_orders',
    'features_recurring_invoices',
    'features_recurring_bills',
    'features_classes',
    'features_locations',
    'features_funds',
    'features_budgets',
    'features_membership',
    'features_fundraising',
    'stripe_account_id',
    'stripe_connected_at',
    'inbound_email_token',
    'inbound_email_enabled',
])]
class Company extends Model
{
    /** @use HasFactory<CompanyFactory> */
    use GeneratesUniqueCompanySlugs, HasFactory, SoftDeletes;

    /**
     * Transient hand-off from the setup wizard: the exact chart-of-accounts rows
     * the user selected. Read by CompanyObserver::created() when present (else it
     * falls back to the jurisdiction's full default chart). Never persisted — it
     * is not a column, fillable, or cast.
     *
     * @var list<array{code: string, name: string, subtype: AccountSubtype, is_system?: bool, system_role?: string, description?: string, gifi_code?: string, parent_code?: string, tax_agencies?: list<string>, source_region?: string}>|null
     */
    public ?array $pendingChartAccounts = null;

    /**
     * Memo for {@see documentLogoDataUri()}, plus the logo path it was computed
     * from. `false` on the key means "not yet resolved" — null is a legitimate
     * path (no logo set), so it can't double as the sentinel.
     */
    private string|null|false $documentLogoMemoKey = false;

    private ?string $documentLogoDataUriMemo = null;

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (Company $company) {
            if (empty($company->slug)) {
                $company->slug = static::generateUniqueCompanySlug($company->name);
            }

            $company->address_country ??= Country::Canada->value;
            $country = Country::tryFrom($company->address_country) ?? Country::Canada;
            $company->currency_code ??= $country->defaultCurrencyCode();
            self::assertSupportedHomeCurrency($company->currency_code);
            $company->fiscal_year_start_month ??= $country->defaultFiscalYearStartMonth();

            if (empty($company->timezone)) {
                $company->timezone = $country->defaultTimezone($company->address_region);
            }

            if (empty($company->locale)) {
                $company->locale = $company->address_region === 'QC'
                    ? 'fr'
                    : (Locales::isSupported(App::getLocale()) ? App::getLocale() : 'en');
            }
        });

        static::updating(function (Company $company) {
            if ($company->isDirty('name')) {
                $company->slug = static::generateUniqueCompanySlug($company->name, $company->id);
            }

            if ($company->isDirty('address_country')
                && $company->getOriginal('address_country') !== null) {
                throw new DomainException('Company country cannot be changed after creation.');
            }

            // Only a change is checked, so a company already on an unsupported
            // currency can still save its other settings.
            if ($company->isDirty('currency_code')) {
                self::assertSupportedHomeCurrency((string) $company->currency_code);
            }
        });
    }

    /**
     * Money assumes two decimals, so a zero- or three-decimal home currency
     * would book amounts the currency can't hold (a ¥1 invoice at 10% posts
     * ¥0.10 tax). See {@see Currency::isSelectable()}.
     */
    private static function assertSupportedHomeCurrency(string $currencyCode): void
    {
        if (! Currency::isSelectable($currencyCode)) {
            throw new DomainException("Home currency [{$currencyCode}] is not supported. Only two-decimal currencies can be used.");
        }
    }

    public function owner(): ?User
    {
        return $this->members()
            ->wherePivot('role', CompanyRole::Owner->value)
            ->first();
    }

    /**
     * The addresses among $emails that belong to no member of this
     * organization, lower-cased: who an email reaches outside it.
     *
     * Only a member's verified address counts as theirs. Anyone can type any
     * address into their profile, and while REQUIRE_EMAIL_VERIFICATION=false
     * nothing stops them using the app afterwards. Without this a member could
     * take a customer's address and mail that customer as if it were a
     * colleague, past the two-factor hold on customer email.
     *
     * @param  iterable<mixed>  $emails
     * @return list<string>
     */
    public function nonMemberEmails(iterable $emails): array
    {
        $lowered = [];

        foreach ($emails as $email) {
            $email = mb_strtolower(trim((string) $email));

            if ($email !== '') {
                $lowered[$email] = $email;
            }
        }

        if ($lowered === []) {
            return [];
        }

        $members = $this->members()
            ->whereIn(DB::raw('LOWER(users.email)'), array_values($lowered))
            ->whereNotNull('users.email_verified_at')
            ->pluck('users.email')
            ->map(fn (mixed $email): string => mb_strtolower((string) $email))
            ->all();

        return array_values(array_diff($lowered, $members));
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'company_members', 'company_id', 'user_id')
            ->using(Membership::class)
            ->withPivot(['role'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    /**
     * @return HasMany<CompanyInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(CompanyInvitation::class);
    }

    /**
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * @return HasMany<JournalEntry, $this>
     */
    public function journalEntries(): HasMany
    {
        return $this->hasMany(JournalEntry::class);
    }

    /**
     * @return HasMany<PayrollRemittance, $this>
     */
    public function payrollRemittances(): HasMany
    {
        return $this->hasMany(PayrollRemittance::class);
    }

    /**
     * @return HasMany<WorkersCompSetting, $this>
     */
    public function workersCompSettings(): HasMany
    {
        return $this->hasMany(WorkersCompSetting::class);
    }

    /**
     * @return HasMany<CompanyCurrency, $this>
     */
    public function currencies(): HasMany
    {
        return $this->hasMany(CompanyCurrency::class);
    }

    /**
     * Whether this currency code is the company's home (functional) currency.
     * Treats a null/empty code as home, so single-currency call paths that omit
     * a currency always resolve to the home currency.
     */
    public function isHomeCurrency(?string $code): bool
    {
        return $code === null || $code === '' || mb_strtoupper($code) === mb_strtoupper((string) $this->currency_code);
    }

    /**
     * The code to print beside a document's amounts: its own currency, or the
     * home currency for a document that carries none.
     */
    public function currencyCodeFor(?string $code): string
    {
        return mb_strtoupper((string) ($code ?: $this->currency_code));
    }

    /**
     * The home currency's symbol ("$" for CAD/USD, "£" for GBP), or the
     * symbol of another currency the company transacts in.
     */
    public function currencySymbol(?string $code = null): string
    {
        return Currency::symbol((string) ($code ?: $this->currency_code ?: 'USD'));
    }

    public function isMulticurrencyEnabled(): bool
    {
        return (bool) $this->multicurrency_enabled;
    }

    /**
     * @return HasMany<CompanyApiKey, $this>
     */
    public function apiKeys(): HasMany
    {
        return $this->hasMany(CompanyApiKey::class);
    }

    /**
     * @return HasMany<TaxAgency, $this>
     */
    public function taxAgencies(): HasMany
    {
        return $this->hasMany(TaxAgency::class);
    }

    /**
     * @return HasOne<InvoiceSetting, $this>
     */
    public function invoiceSettings(): HasOne
    {
        return $this->hasOne(InvoiceSetting::class);
    }

    /**
     * The persisted invoice template settings, or a fresh unsaved instance
     * hydrated with defaults so callers (e.g. the print PDF) always have a
     * settings object even before the user visits the settings page.
     */
    public function invoiceSettingsOrNew(): InvoiceSetting
    {
        return $this->invoiceSettings
            ?? new InvoiceSetting(['company_id' => $this->id, ...InvoiceSetting::defaults()]);
    }

    /**
     * Where "CC my business email" sends the copy of a customer email: the
     * organization's own addresses, else the one customer replies go to, else the
     * sender's, so a ticked box always copies someone.
     *
     * @return list<string>
     */
    public function businessEmailsFor(?User $sender): array
    {
        $own = [$this->email, ...($this->additional_emails ?? [])];

        foreach ([$own, [$this->invoiceSettingsOrNew()->email_from_address], [$sender?->email]] as $emails) {
            $emails = array_values(array_filter(array_map(fn (?string $email): string => trim((string) $email), $emails)));

            if ($emails !== []) {
                return $emails;
            }
        }

        return [];
    }

    /**
     * The message an invoice email to this customer starts from: the customer's
     * own, else the organization's, else the built-in text in the language the
     * rest of the email is written in. A typed message is never translated.
     * The built-in text doesn't ask for payment of an invoice for 0.00.
     */
    public function invoiceEmailMessageFor(?Contact $contact, bool $nothingToPay = false): string
    {
        return $this->firstEmailMessage(
            $contact,
            [$contact?->invoice_email_message, $this->invoiceSettingsOrNew()->email_default_message],
            fn (): string => match (true) {
                ! $this->invoiceSettingsOrNew()->email_include_link => __('Please find your invoice attached.'),
                $nothingToPay => __('Please find your invoice attached. You can view it online using the button below.'),
                default => __('Please find your invoice attached. You can view and pay it online using the button below.'),
            },
        );
    }

    /**
     * The same for an estimate email, which has its own two messages.
     */
    public function estimateEmailMessageFor(?Contact $contact): string
    {
        return $this->firstEmailMessage(
            $contact,
            [$contact?->estimate_email_message, $this->invoiceSettingsOrNew()->estimate_email_default_message],
            fn (): string => __('Please find your estimate attached. You can view it online and accept or reject it using the button below.'),
        );
    }

    /**
     * @param  list<string|null>  $messages
     * @param  Closure(): string  $builtIn
     */
    private function firstEmailMessage(?Contact $contact, array $messages, Closure $builtIn): string
    {
        foreach ($messages as $message) {
            if (filled($message)) {
                return (string) $message;
            }
        }

        return Locales::using(Locales::forDocument($contact, $this), $builtIn);
    }

    /**
     * Determine if posting on the given date is blocked by the company lock date.
     * A date inside the closed period counts as open while the user's confirmed
     * override is running ({@see PeriodLockOverride}).
     */
    public function isLockedFor(CarbonInterface $date): bool
    {
        return $this->isInClosedPeriod($date)
            && ! PeriodLockOverride::allows($this, $date);
    }

    /**
     * Whether the date falls on or before the lock date, ignoring any override.
     */
    public function isInClosedPeriod(CarbonInterface $date): bool
    {
        return $this->lock_date !== null
            && $date->lessThanOrEqualTo($this->lock_date);
    }

    /**
     * Whether this company requires two-factor authentication of the user (its
     * owner and administrators) and they haven't turned it on. The Owner by
     * role as well: a read-only organization leaves even the Owner view-only
     * permissions, but they can still export its backup and delete it.
     */
    public function awaitsTwoFactorFrom(User $user): bool
    {
        // An organization restored into the desktop edition may ask for what it
        // doesn't have.
        return $this->require_two_factor
            && ! Desktop::enabled()
            && ! $user->hasEnabledTwoFactorAuthentication()
            && ($user->permissions($this)->requiresTwoFactor() || $user->ownsCompany($this));
    }

    public function lockMode(): PeriodLockMode
    {
        return $this->lock_mode ?? PeriodLockMode::Block;
    }

    /**
     * The current date and time in this company's timezone. The single source
     * for "now"/"today" when defaulting transaction dates and report ranges, so
     * a late-evening entry posts on the local calendar day rather than the UTC
     * one. Callers chain ->toDateString(), ->addDays(), ->startOfMonth(), etc.
     */
    public function currentDateTime(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone ?: 'UTC');
    }

    /**
     * A stored UTC time (when a return was filed, a reconciliation completed)
     * on this company's clock, for showing on a page or a printout.
     */
    public function localTime(?CarbonInterface $at): ?string
    {
        return $at === null
            ? null
            : CarbonImmutable::instance($at)->setTimezone($this->timezone ?: 'UTC')->toDateTimeString();
    }

    /**
     * Curated timezone choices for the company settings picker, label => IANA
     * identifier, ordered roughly west-to-east by UTC offset. A popular subset
     * covering the major business regions worldwide — any valid IANA id is
     * still accepted on save for anything not listed here.
     *
     * @return array<string, string>
     */
    public static function timezoneOptions(): array
    {
        return [
            // Americas
            'Hawaii' => 'Pacific/Honolulu',
            'Alaska' => 'America/Anchorage',
            'Pacific Time (US)' => 'America/Los_Angeles',
            'British Columbia (no DST)' => 'America/Vancouver',
            'Yukon (no DST)' => 'America/Whitehorse',
            'Mountain Time (US & Canada)' => 'America/Denver',
            'Arizona (no DST)' => 'America/Phoenix',
            'Central Time (US & Canada)' => 'America/Chicago',
            'Mexico City' => 'America/Mexico_City',
            'Eastern Time (US & Canada)' => 'America/New_York',
            'Atlantic Time (Canada)' => 'America/Halifax',
            'Newfoundland (Canada)' => 'America/St_Johns',
            'São Paulo' => 'America/Sao_Paulo',
            'Buenos Aires' => 'America/Argentina/Buenos_Aires',

            // UTC
            'UTC' => 'UTC',

            // Europe & Africa
            'London, Dublin, Lisbon' => 'Europe/London',
            'Central European (Paris, Berlin, Madrid, Rome)' => 'Europe/Paris',
            'Eastern European (Athens, Helsinki)' => 'Europe/Athens',
            'Lagos, West Africa' => 'Africa/Lagos',
            'Cairo' => 'Africa/Cairo',
            'Johannesburg' => 'Africa/Johannesburg',
            'Moscow' => 'Europe/Moscow',

            // Middle East & Asia
            'Dubai' => 'Asia/Dubai',
            'Karachi' => 'Asia/Karachi',
            'India (Mumbai, Delhi, Kolkata)' => 'Asia/Kolkata',
            'Dhaka' => 'Asia/Dhaka',
            'Bangkok, Jakarta' => 'Asia/Bangkok',
            'Singapore' => 'Asia/Singapore',
            'Hong Kong' => 'Asia/Hong_Kong',
            'China (Beijing, Shanghai)' => 'Asia/Shanghai',
            'Tokyo' => 'Asia/Tokyo',
            'Seoul' => 'Asia/Seoul',

            // Oceania
            'Perth' => 'Australia/Perth',
            'Sydney, Melbourne' => 'Australia/Sydney',
            'Auckland' => 'Pacific/Auckland',
        ];
    }

    /**
     * The jurisdiction this company operates under. Drives terminology
     * (cheque/check, postal/zip, province/state) and the seeded defaults.
     * Falls back to Canada for legacy rows missing an address_country.
     */
    public function getJurisdictionAttribute(): Country
    {
        return Country::tryFrom((string) $this->address_country) ?? Country::Canada;
    }

    /**
     * The page size this organization's PDFs print on: its own choice, or its
     * country's default (Letter in Canada and the US, A4 elsewhere).
     */
    public function paperSize(): PaperSize
    {
        return $this->paper_size ?? PaperSize::defaultFor($this->jurisdiction);
    }

    /**
     * Whether this company may use the given jurisdiction-locked capability. The
     * single entry point every jurisdiction guard reads from; resolution (and the
     * Canada/US matrix) lives in {@see JurisdictionProfile}.
     */
    public function supports(JurisdictionCapability $capability): bool
    {
        return JurisdictionProfile::for($this)->supports($capability);
    }

    /**
     * The company's legal tier, falling back to the default implied by its
     * organization type when none was explicitly chosen (a NonProfit defaults to
     * a non-profit corporation, a Club to an unincorporated association, etc.).
     */
    public function resolvedLegalStructure(): ?LegalStructure
    {
        return $this->legal_structure
            ?? ($this->organization_type !== null ? LegalStructure::fromOrganizationType($this->organization_type) : null);
    }

    /**
     * Whether the GIFI Statement applies — i.e. the company files a T2 (a
     * for-profit corporation or a non-profit corporation). Partnerships file the
     * T5013 and sole proprietors the T2125; both use GIFI lines but have their own
     * reports. See {@see JurisdictionProfile}.
     */
    public function usesGifi(): bool
    {
        return $this->supports(JurisdictionCapability::GifiStatement);
    }

    /** Whether the company files the T5013 partnership return. */
    public function filesT5013(): bool
    {
        return $this->supports(JurisdictionCapability::T5013);
    }

    /** Whether the company files the T2125 statement of business activities. */
    public function filesT2125(): bool
    {
        return $this->supports(JurisdictionCapability::T2125);
    }

    /**
     * Whether per-account GIFI line mapping is useful for this company (it files a
     * T2, T5013, or T2125 — all built on GIFI line codes).
     */
    public function mapsGifiCodes(): bool
    {
        return $this->supports(JurisdictionCapability::GifiCodeMapping);
    }

    /**
     * Whether the Canadian payroll module is available. Payroll is Canada-only
     * (CPP/EI/T4127) and opt-in per company via the features_payroll flag, or
     * granted by the site admin via the payroll_admin_enabled_at override.
     */
    public function usesPayroll(): bool
    {
        return $this->supports(JurisdictionCapability::Payroll);
    }

    /**
     * The CRA payroll program account (BN15, e.g. 123456789RP0001) from the
     * Business Number and RP account in Payroll settings, or null when they are
     * missing or do not form one. T4 and T4A slips, their summaries and the
     * ROE are filed under this account — never under the GST/HST number in
     * tax_number, which is the RT program.
     */
    public function payrollAccountNumber(): ?string
    {
        return PayrollAccountNumber::compose($this->payroll_business_number, $this->payroll_rp_account);
    }

    /**
     * Whether a sidebar/route section is reachable for this specific company.
     * Layers the platform-wide kill switch ({@see SiteSettings::sectionEnabled})
     * with per-company admin overrides — currently only Payroll has one. When
     * the global Payroll section is off but `payroll_admin_enabled_at` is set,
     * this single tenant still sees Payroll while everyone else does not.
     */
    public function sectionEnabled(Section $section): bool
    {
        if (SiteSettings::sectionEnabled($section)) {
            return true;
        }

        return match ($section) {
            Section::Payroll => $this->payroll_admin_enabled_at !== null,
            default => false,
        };
    }

    /**
     * Whether an optional pay-statement line item is shown, from the per-company
     * `settings['pay_statement']` map. Legislatively required items are forced on
     * by the renderer regardless of this toggle (see PayStatementJurisdiction).
     */
    public function payStatementSetting(string $key, bool $default = true): bool
    {
        return (bool) data_get($this->settings, 'pay_statement.'.$key, $default);
    }

    /**
     * What a pay statement email carries (Settings → Payroll): the PDF, a link
     * to the employee portal, or both. Never neither, or it would say nothing.
     *
     * @return array{pdf: bool, link: bool}
     */
    public function payStatementEmailContents(): array
    {
        $link = $this->payStatementSetting('email_link');

        return ['pdf' => $this->payStatementSetting('email_pdf') || ! $link, 'link' => $link];
    }

    /**
     * Whether the getting-started tips feature is switched on for this company.
     * Set to true at creation for every new company (see CreateCompany) and
     * re-armed when an owner clicks "Show getting-started tips" in settings.
     * Existing companies created before the feature have no flag and stay off.
     */
    public function onboardingEnabled(): bool
    {
        return (bool) data_get($this->settings, 'onboarding.enabled', false);
    }

    /**
     * The tip keys the company has checked off, from
     * `settings['onboarding']['completed']`.
     *
     * @return list<string>
     */
    public function onboardingCompletedTips(): array
    {
        return array_values((array) data_get($this->settings, 'onboarding.completed', []));
    }

    /**
     * Whether the owner has X-closed the tips box. Re-armed (false) when they
     * click "Show getting-started tips" in settings.
     */
    public function onboardingDismissed(): bool
    {
        return (bool) data_get($this->settings, 'onboarding.dismissed', false);
    }

    /**
     * Persist the company's onboarding state, merging into the existing
     * `settings` JSON without disturbing other keys.
     *
     * @param  array{enabled?: bool, completed?: list<string>, dismissed?: bool}  $state
     */
    public function setOnboardingState(array $state): void
    {
        $settings = $this->settings ?? [];
        $settings['onboarding'] = array_merge($settings['onboarding'] ?? [], $state);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * The organization's master switch for AI. On by default; an owner turns
     * it off on the organization settings page. While off, nothing from this
     * organization is sent to an AI service (daily insight wording, receipt
     * reading, category suggestions, bank-statement import) and both MCP
     * servers refuse it (see EnsureAiFeaturesEnabled). Each feature's own
     * opt-in is kept and applies again once the switch is back on.
     *
     * A new AI feature must check this, directly or through one of the
     * `*Enabled()` methods below.
     */
    public function aiFeaturesEnabled(): bool
    {
        return (bool) data_get($this->settings, 'ai.enabled', true);
    }

    /**
     * Persist the organization's AI preferences, merging into the existing
     * `settings` JSON without disturbing other keys.
     *
     * @param  array{enabled?: bool}  $state
     */
    public function setAiState(array $state): void
    {
        $settings = $this->settings ?? [];
        $settings['ai'] = array_merge($settings['ai'] ?? [], $state);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * Whether AI-phrased daily insights are in effect for this company: it has
     * opted in and its AI master switch is on. Default OFF: until an owner
     * flips the switch (and the operator has enabled insights AI with an
     * Anthropic key — see config/insights.php), narration is fully
     * deterministic and nothing leaves the server.
     */
    public function insightsAiNarrationEnabled(): bool
    {
        return $this->aiFeaturesEnabled() && $this->insightsAiNarrationOptedIn();
    }

    /**
     * The saved daily-insight choice on its own, whatever the AI master switch
     * says. For the settings page; everything else asks
     * {@see self::insightsAiNarrationEnabled()}.
     */
    public function insightsAiNarrationOptedIn(): bool
    {
        return (bool) data_get($this->settings, 'insights.ai_narration', false);
    }

    /**
     * Persist the company's daily-insight preferences, merging into the
     * existing `settings` JSON without disturbing other keys.
     *
     * @param  array{ai_narration?: bool}  $state
     */
    public function setInsightsState(array $state): void
    {
        $settings = $this->settings ?? [];
        $settings['insights'] = array_merge($settings['insights'] ?? [], $state);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * The service-charge / interest accounts last used when reconciling a bank
     * account, keyed by bank account id under `settings['reconciliation']['defaults']`,
     * so the reconcile form pre-selects what the bookkeeper chose last month.
     *
     * @return array{service_charge_account_id?: int, interest_account_id?: int}
     */
    public function reconciliationDefaults(int $bankAccountId): array
    {
        return (array) data_get($this->settings, 'reconciliation.defaults.'.$bankAccountId, []);
    }

    /**
     * Remember the accounts chosen for a bank account's reconciliation, merging
     * into the existing `settings` JSON without disturbing other keys.
     *
     * @param  array{service_charge_account_id?: int, interest_account_id?: int}  $state
     */
    public function setReconciliationDefaults(int $bankAccountId, array $state): void
    {
        $settings = $this->settings ?? [];
        $current = (array) data_get($settings, 'reconciliation.defaults.'.$bankAccountId, []);

        data_set($settings, 'reconciliation.defaults.'.$bankAccountId, array_merge($current, $state));

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * Whether AI receipt OCR on the document inbox is in effect for this
     * company: it has opted in and its AI master switch is on. The per-company
     * half of the doubly-opt-in gate (the operator half is
     * config('inbox.ai.enabled') + an Anthropic key — see InboxServiceProvider).
     * Default OFF: until an owner flips it, inbox documents go straight to manual
     * review and nothing is ever sent to Anthropic. Mirrors
     * {@see self::insightsAiNarrationEnabled()}.
     */
    public function inboxOcrEnabled(): bool
    {
        return $this->aiFeaturesEnabled() && $this->inboxOcrOptedIn();
    }

    /**
     * The saved receipt-OCR choice on its own, whatever the AI master switch
     * says. For the settings page; everything else asks
     * {@see self::inboxOcrEnabled()}.
     */
    public function inboxOcrOptedIn(): bool
    {
        return (bool) data_get($this->settings, 'inbox.ocr_enabled', false);
    }

    /**
     * Persist the company's document-inbox preferences, merging into the existing
     * `settings` JSON without disturbing other keys.
     *
     * @param  array{ocr_enabled?: bool}  $state
     */
    public function setInboxState(array $state): void
    {
        $settings = $this->settings ?? [];
        $settings['inbox'] = array_merge($settings['inbox'] ?? [], $state);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * Whether the AI layer of bank-statement import (column mapping for an
     * unrecognized CSV, reading a PDF the text extractor can't) is in effect
     * for this company: it has opted in and its AI master switch is on. The
     * per-company half of the doubly-opt-in gate (the operator half is
     * config('banking.statement_import.ai.enabled') + an Anthropic key — see
     * BankingServiceProvider). Default OFF: until an owner flips it, imports
     * stay deterministic and no statement leaves the server. Mirrors
     * {@see self::insightsAiNarrationEnabled()}.
     */
    public function bankImportAiEnabled(): bool
    {
        return $this->aiFeaturesEnabled() && $this->bankImportAiOptedIn();
    }

    /**
     * The saved bank-import AI choice on its own, whatever the AI master
     * switch says. For the settings page; everything else asks
     * {@see self::bankImportAiEnabled()}.
     */
    public function bankImportAiOptedIn(): bool
    {
        return (bool) data_get($this->settings, 'banking.ai_import', false);
    }

    /**
     * Persist the company's banking preferences, merging into the existing
     * `settings` JSON without disturbing other keys.
     *
     * @param  array{ai_import?: bool}  $state
     */
    public function setBankingState(array $state): void
    {
        $settings = $this->settings ?? [];
        $settings['banking'] = array_merge($settings['banking'] ?? [], $state);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * Whether agentic (write-enabled) MCP is in effect for this company: it
     * has opted in and its AI master switch is on. The per-company half of the
     * doubly-opt-in gate (the operator half is config('mcp.write_enabled') —
     * see ProposesWrites::requireAgenticWritesEnabled()). Default OFF. Mirrors
     * {@see self::insightsAiNarrationEnabled()}.
     */
    public function agenticWritesEnabled(): bool
    {
        return $this->aiFeaturesEnabled() && $this->agenticWritesOptedIn();
    }

    /**
     * The saved agentic-writes choice on its own, whatever the AI master
     * switch says. For the settings page; everything else asks
     * {@see self::agenticWritesEnabled()}.
     */
    public function agenticWritesOptedIn(): bool
    {
        return (bool) data_get($this->settings, 'mcp.agentic_writes', false);
    }

    /**
     * Persist the company's MCP preferences, merging into the existing `settings`
     * JSON without disturbing other keys.
     *
     * @param  array{agentic_writes?: bool}  $state
     */
    public function setMcpState(array $state): void
    {
        $settings = $this->settings ?? [];
        $settings['mcp'] = array_merge($settings['mcp'] ?? [], $state);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * Whether members with the Delete permission may delete posted and voided
     * transactions (QuickBooks Desktop's Edit › Delete), not just drafts. On
     * by default; an owner can turn it off for void-only books, as some
     * auditors prefer. See App\Services\Deletion\TransactionDeleter.
     */
    public function allowsTransactionDeletion(): bool
    {
        return (bool) data_get($this->settings, 'transactions.allow_delete', true);
    }

    /**
     * Persist the delete setting, merging into the existing `settings` JSON
     * without disturbing other keys.
     */
    public function setTransactionDeletionAllowed(bool $allowed): void
    {
        $settings = $this->settings ?? [];
        $settings['transactions'] = array_merge($settings['transactions'] ?? [], ['allow_delete' => $allowed]);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * The scheduled work this organization has on hold because it is a
     * restored copy ({@see CopiedSchedules}). Empty for every other one.
     *
     * @return list<ScheduledWork>
     */
    public function pausedScheduledWork(): array
    {
        return ScheduledWork::fromStored(data_get($this->settings, 'paused_scheduled_work'));
    }

    public function pausesScheduledWork(ScheduledWork $work): bool
    {
        return in_array($work, $this->pausedScheduledWork(), true);
    }

    /**
     * Persist which scheduled work is on hold, without disturbing the other
     * keys in the `settings` JSON.
     *
     * @param  list<ScheduledWork>  $paused
     */
    public function setPausedScheduledWork(array $paused): void
    {
        $this->forceFill(['settings' => ScheduledWork::pausedIn($this->settings, $paused)])->save();
    }

    /**
     * Whether this company records the business share of mixed-use expenses
     * (a home phone used 60% for work): Expense accounts carry a default
     * Business use %, and purchase lines book only that share of the receipt.
     * Off by default. It governs what the forms show and pre-fill; a line that
     * already carries a percent keeps it either way.
     */
    public function tracksBusinessUse(): bool
    {
        return (bool) data_get($this->settings, 'expenses.business_use', false);
    }

    /**
     * Persist the business-use setting, merging into the existing `settings`
     * JSON without disturbing other keys.
     */
    public function setBusinessUseTracking(bool $enabled): void
    {
        $settings = $this->settings ?? [];
        $settings['expenses'] = array_merge($settings['expenses'] ?? [], ['business_use' => $enabled]);

        $this->forceFill(['settings' => $settings])->save();
    }

    /**
     * Whether this company is a registered Canadian charity — and so can issue
     * official donation receipts and file the T3010. The one rule for both: the
     * filing profile, the reports, the receipts and the sidebar all ask here.
     *
     * A receipt is a legal document only a registered charity may issue, so being
     * set up as one isn't enough: the CRA registration number has to be on file.
     * {@see FilingProfile::whyNotRegisteredCharity()} says what is missing.
     */
    public function isRegisteredCharity(): bool
    {
        return $this->isSetUpAsCharity() && filled($this->charity_registration_number);
    }

    /**
     * Whether the settings say this is a Canadian charity, with or without its CRA
     * registration number. Either field may say so. The Charity type does, whatever
     * legal structure it recorded: most registered charities are incorporated, so
     * "Non-profit corporation" is just as true of them. So does the Registered
     * charity legal structure, which is how a non-profit or club that registers
     * later says so, as the type is set once.
     */
    public function isSetUpAsCharity(): bool
    {
        return $this->jurisdiction === Country::Canada
            && ($this->organization_type === OrganizationType::Charity
                || ($this->organization_type?->isNonProfit() && $this->resolvedLegalStructure() === LegalStructure::RegisteredCharity));
    }

    /**
     * Whether the donation receipt pages open: for a registered charity, and for
     * an organization that has receipts on file though it isn't one now. It can
     * still read, print and void those (the CRA has them kept), but not issue any.
     */
    public function canOpenDonationReceipts(): bool
    {
        return $this->isRegisteredCharity()
            || DonationReceipt::query()->withoutGlobalScopes()->where('company_id', $this->id)->whereNull('deleted_at')->exists();
    }

    /**
     * Whether the company accounts for restricted contributions under the ASNPO
     * deferral method. A null method on a non-profit is treated as deferral (the
     * default), so reports always have a concrete method to present.
     */
    public function usesDeferralMethod(): bool
    {
        return (bool) $this->organization_type?->isNonProfit()
            && $this->contribution_method !== ContributionMethod::RestrictedFund;
    }

    /**
     * Whether the company uses the ASNPO restricted fund method (true fund
     * accounting). The Fund dimension is gated on this.
     */
    public function usesRestrictedFundMethod(): bool
    {
        return $this->contribution_method === ContributionMethod::RestrictedFund;
    }

    /**
     * Whether the Fund dimension is active: the funds feature is enabled and the
     * company uses the restricted fund method. The single gate for fund pickers,
     * filters, and per-fund reporting.
     */
    public function tracksFunds(): bool
    {
        return $this->features_funds && $this->usesRestrictedFundMethod();
    }

    /**
     * Whether the inventory module is active: tracking stock on items, backed by
     * the system Inventory Asset + COGS accounts that inventory postings resolve
     * through. Opt-in per company via the features_inventory flag.
     */
    public function usesInventory(): bool
    {
        return (bool) $this->features_inventory;
    }

    /**
     * Whether a document line can carry a second sales tax. Always true: any
     * company may apply two taxes to a line (e.g. federal GST plus a provincial
     * PST/RST/QST), each computed on the line subtotal independently and remitted
     * to its own agency — they never combine into one rate. Drives the secondary
     * tax picker in document forms and the itemized second tax on printed documents.
     * (Companies in a PST province additionally get that tax auto-seeded, but the
     * second slot is available everywhere.)
     */
    public function usesSecondaryTax(): bool
    {
        return true;
    }

    /**
     * Whether tax pickers point out that a line can take a second tax. UK VAT is
     * a single code, so the hint would only mislead there.
     */
    public function suggestsSecondTax(): bool
    {
        return $this->jurisdiction !== Country::UnitedKingdom;
    }

    /**
     * The provincial sales tax levied by the company's province, or null if
     * in an HST province, a GST-only province/territory, or outside Canada.
     */
    public function provincialSalesTax(): ?ProvincialSalesTax
    {
        if ($this->jurisdiction !== Country::Canada) {
            return null;
        }

        return ProvincialSalesTax::forRegion($this->address_region);
    }

    /**
     * The tax agency administering the company's provincial sales tax (e.g.
     * Revenu Québec for QC, BC Ministry of Finance for BC), or any active
     * provincial/secondary tax agency carrying a registration number.
     */
    public function provincialTaxAgency(): ?TaxAgency
    {
        $pst = $this->provincialSalesTax();

        // HST provinces, GST-only territories, and non-Canadian companies have no
        // separate provincial registration to print.
        if ($pst === null) {
            return null;
        }

        $agency = TaxAgency::withoutGlobalScopes()
            ->where('company_id', $this->id)
            ->where('name', $pst->agencyName())
            ->first();

        if ($agency) {
            return $agency;
        }

        $account = Account::withoutGlobalScopes()
            ->where('company_id', $this->id)
            ->where('code', '2210')
            ->first();

        if ($account) {
            $agency = TaxAgency::withoutGlobalScopes()
                ->where('company_id', $this->id)
                ->where('payable_account_id', $account->id)
                ->first();

            if ($agency) {
                return $agency;
            }
        }

        // Fallback: any active agency with a registration number other than the
        // federal one. The federal agency is identified by its payable account
        // (2200) so a renamed CRA agency is still excluded; the name check covers
        // a chart whose 2200 account was renumbered.
        $craAccount = Account::withoutGlobalScopes()
            ->where('company_id', $this->id)
            ->where('code', '2200')
            ->first();

        return TaxAgency::withoutGlobalScopes()
            ->where('company_id', $this->id)
            ->where('is_active', true)
            ->whereNotNull('registration_number')
            ->where('registration_number', '!=', '')
            ->when($craAccount, fn ($q) => $q->where('payable_account_id', '!=', $craAccount->id))
            ->where('name', '!=', 'Canada Revenue Agency')
            ->first();
    }

    /**
     * The provincial tax registration number (e.g. Revenu Québec TVQ/QST number).
     */
    public function provincialTaxNumber(): ?string
    {
        return $this->provincialTaxAgency()?->registration_number;
    }

    /**
     * Display label for the provincial sales tax (e.g. QST/TVQ for Quebec, PST for BC).
     */
    public function provincialTaxLabel(): string
    {
        $pst = $this->provincialSalesTax();
        if ($pst !== null) {
            return $pst->taxLabel();
        }

        $agency = $this->provincialTaxAgency();
        if ($agency) {
            if (str_contains($agency->name, 'Québec') || str_contains($agency->name, 'Quebec')) {
                return __('QST');
            }
            if (str_contains($agency->name, 'Manitoba')) {
                return __('RST');
            }
            if (str_contains($agency->name, 'Columbia') || str_contains($agency->name, 'Saskatchewan')) {
                return __('PST');
            }

            return $agency->label();
        }

        return __('PST');
    }

    /**
     * Whether the Membership module is active: tracking members, billing dues as
     * invoices, and membership reporting. Opt-in per company and available to any
     * organization type (clubs, gyms, associations — not just non-profits).
     */
    public function tracksMembership(): bool
    {
        return (bool) $this->features_membership;
    }

    /**
     * Whether the Fundraising module is active: recording donations and grants and
     * their reporting. Opt-in per company and available to any organization type.
     * Note: issuing official CRA donation receipts and filing the T3010 remain
     * gated on {@see self::isRegisteredCharity()}, not on this flag.
     */
    public function tracksFundraising(): bool
    {
        return (bool) $this->features_fundraising;
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_personal' => 'boolean',
            'multicurrency_enabled' => 'boolean',
            'industry' => Industry::class,
            'organization_type' => OrganizationType::class,
            'legal_structure' => LegalStructure::class,
            'contribution_method' => ContributionMethod::class,
            'setup_completed_at' => 'datetime',
            'lock_date' => 'date:Y-m-d',
            'lock_mode' => PeriodLockMode::class,
            'paper_size' => PaperSize::class,
            'money_format' => MoneyFormat::class,
            'fiscal_year_start_month' => 'integer',
            'document_logo_max_height' => 'integer',
            'auto_apply_customer_credits' => 'boolean',
            'warn_duplicate_bill_no' => 'boolean',
            'cheque_offset_x' => 'decimal:2',
            'cheque_offset_y' => 'decimal:2',
            'require_two_factor' => 'boolean',
            'costing_method' => CostingMethod::class,
            'settings' => 'array',
            'features_employees' => 'boolean',
            'features_payroll' => 'boolean',
            'qhsf_rate_bp' => 'integer',
            'cnesst_rate_bp' => 'integer',
            'wsdrf_applicable' => 'boolean',
            'payroll_standard_annual_hours' => 'integer',
            'payroll_overtime_weekly_threshold_hours' => 'decimal:2',
            'payroll_banked_overtime_liability' => 'boolean',
            'portal_team_calendar' => 'boolean',
            'payroll_federally_regulated' => 'boolean',
            'payroll_remittance_frequency' => RemittanceFrequency::class,
            'payroll_dental_benefits_code' => DentalBenefitsCode::class,
            'features_inventory' => 'boolean',
            'features_fixed_assets' => 'boolean',
            'features_estimates' => 'boolean',
            'features_sales_orders' => 'boolean',
            'features_purchase_orders' => 'boolean',
            'features_recurring_invoices' => 'boolean',
            'features_recurring_bills' => 'boolean',
            'features_classes' => 'boolean',
            'features_locations' => 'boolean',
            'features_funds' => 'boolean',
            'features_budgets' => 'boolean',
            'features_membership' => 'boolean',
            'features_fundraising' => 'boolean',
            'stripe_connected_at' => 'datetime',
            'stripe_disconnected_at' => 'datetime',
            'payroll_admin_enabled_at' => 'datetime',
            'purge_at' => 'datetime',
            'inbound_email_enabled' => 'boolean',
            'additional_emails' => 'array',
        ];
    }

    /**
     * Whether this company has a Stripe account linked at all (healthy or broken).
     * Drives the "connected" record in company settings; gate actual card
     * collection on {@see self::canAcceptCardPayments()} instead.
     */
    public function hasStripeConnected(): bool
    {
        return $this->stripe_account_id !== null;
    }

    /**
     * Whether the company can currently take card payments in the customer
     * portal: a Stripe account is linked and its connection has not been flagged
     * broken. A revoked/severed connection trips this to false so the portal
     * degrades gracefully instead of every customer hitting a failed charge.
     * Also false for a home currency Money can't represent: Stripe reads a
     * zero-decimal amount in whole units, so ¥1,000 (stored as 100000) would
     * charge ¥100,000.
     */
    public function canAcceptCardPayments(): bool
    {
        return $this->stripe_account_id !== null
            && $this->stripe_disconnected_at === null
            && Currency::isSelectable((string) $this->currency_code);
    }

    /**
     * Whether a previously-working Stripe connection has stopped working and the
     * owner needs to reconnect. Drives the reconnect prompt in company settings.
     */
    public function stripeConnectionNeedsAttention(): bool
    {
        return $this->stripe_account_id !== null && $this->stripe_disconnected_at !== null;
    }

    /**
     * Flag the linked Stripe connection as broken (its access was revoked or the
     * account is no longer reachable with the platform key). Idempotent: returns
     * true only on the first transition, so the caller alerts the owner once and
     * subsequent failed charges don't re-alert.
     */
    public function markStripeConnectionBroken(): bool
    {
        if ($this->stripe_account_id === null || $this->stripe_disconnected_at !== null) {
            return false;
        }

        $this->forceFill(['stripe_disconnected_at' => now()])->save();

        return true;
    }

    public function canChangeCostingMethod(): bool
    {
        return ! StockMovement::query()->where('company_id', $this->id)->exists();
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function brandDisplayName(): string
    {
        return filled($this->brand_name) ? $this->brand_name : $this->name;
    }

    public function brandInitials(): string
    {
        if (filled($this->brand_initials)) {
            return mb_strtoupper($this->brand_initials);
        }

        $words = preg_split('/\s+/', trim((string) $this->name)) ?: [];
        $letters = array_map(fn ($w) => mb_substr($w, 0, 1), array_slice(array_filter($words), 0, 2));

        return mb_strtoupper(implode('', $letters)) ?: '?';
    }

    public function brandTextColor(): string
    {
        return $this->brand_text_color ?: '#ffffff';
    }

    public function brandBackgroundColor(): string
    {
        return $this->brand_background_color ?: '#18181b';
    }

    public function logoUrl(): ?string
    {
        if (! $this->logo_path) {
            return null;
        }

        return Storage::disk(StorageDisks::logos())->url($this->logo_path);
    }

    public function documentLogoUrl(): ?string
    {
        $path = $this->document_logo_path ?: $this->logo_path;

        if (! $path) {
            return null;
        }

        return Storage::disk(StorageDisks::logos())->url($path);
    }

    /**
     * Delete a logo file this organization is done with. Copies restored before
     * 1.5.0 share their original's file, so one another organization still
     * names, deleted or not, is left for it.
     *
     * @return bool false when the disk refused to delete it
     */
    public function deleteLogoFile(string $path): bool
    {
        $shared = self::withTrashed()
            ->whereKeyNot($this->getKey())
            ->where(fn (Builder $query) => $query->where('logo_path', $path)->orWhere('document_logo_path', $path))
            ->exists();

        return $shared || Storage::disk(StorageDisks::logos())->delete($path);
    }

    /**
     * The logo used on printed documents (invoices, estimates, …) as a base64
     * data URI for reliable embedding in dompdf, or null when no logo is set.
     * Falls back to the sidebar branding logo so companies that only set that
     * one still get a logo on their documents.
     *
     * This is the *only* way a logo reaches a PDF: dompdf runs with
     * `enable_remote` disabled, so it cannot fetch the image by URL.
     *
     * Memoized because on object storage each call is three network round trips
     * (exists + mimeType + get), and a multi-document report bundle renders the
     * same header many times over. The memo is keyed on the resolved path, so
     * replacing the logo on a live instance recomputes rather than going stale —
     * uploads always land on a fresh randomly-named path.
     */
    public function documentLogoDataUri(): ?string
    {
        $path = $this->document_logo_path ?: $this->logo_path;

        if ($this->documentLogoMemoKey === $path) {
            return $this->documentLogoDataUriMemo;
        }

        $this->documentLogoMemoKey = $path;

        $disk = Storage::disk(StorageDisks::logos());

        if (! $path || ! $disk->exists($path)) {
            return $this->documentLogoDataUriMemo = null;
        }

        $mime = $disk->mimeType($path) ?: 'image/png';

        return $this->documentLogoDataUriMemo = 'data:'.$mime.';base64,'.base64_encode($disk->get($path));
    }

    /**
     * The logo for the top of an email, at the size it shows, or null when there is
     * none an email can carry: many mail apps block SVG, so only PNG, JPEG and GIF
     * count. The document logo comes first, as on the PDF, then the sidebar one.
     *
     * @return array{data: string, name: string, mime: string, width: int, height: int}|null
     */
    public function emailLogo(): ?array
    {
        $disk = Storage::disk(StorageDisks::logos());

        foreach (array_filter([$this->document_logo_path, $this->logo_path]) as $path) {
            $data = $disk->exists($path) ? (string) $disk->get($path) : '';
            $size = $data !== '' ? @getimagesizefromstring($data) : false;
            $extension = match ($size[2] ?? null) {
                IMAGETYPE_PNG => 'png',
                IMAGETYPE_JPEG => 'jpg',
                IMAGETYPE_GIF => 'gif',
                default => null,
            };

            if ($size === false || $extension === null || $size[0] < 1 || $size[1] < 1) {
                continue;
            }

            // Sized in the markup, since Outlook ignores max-height: no taller than
            // on documents, no wider than the message, and never enlarged.
            $scale = min(1, $this->documentLogoMaxHeight() / $size[1], 500 / $size[0]);

            return [
                'data' => $data,
                'name' => 'logo.'.$extension,
                'mime' => $size['mime'],
                'width' => max(1, (int) round($size[0] * $scale)),
                'height' => max(1, (int) round($size[1] * $scale)),
            ];
        }

        return null;
    }

    public function documentLogoMaxHeight(): int
    {
        return $this->document_logo_max_height ?: 64;
    }
}
