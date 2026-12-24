<?php

use App\Actions\Fundraising\EnsureFundraisingAccounts;
use App\Actions\Inventory\EnsureInventoryAccounts;
use App\Actions\MasterData\EnsureDefaultFund;
use App\Actions\Payroll\EnsurePayrollAccounts;
use App\Actions\Payroll\EnsureReimbursementAccount;
use App\Enums\Activity;
use App\Enums\AuditAction;
use App\Enums\ContributionMethod;
use App\Enums\Country;
use App\Enums\LegalStructure;
use App\Enums\MoneyFormat;
use App\Enums\OrganizationType;
use App\Enums\PaperSize;
use App\Enums\PeriodLockMode;
use App\Enums\PermissionAction;
use App\Enums\Section;
use App\Enums\SecurityEvent;
use App\Models\Company;
use App\Rules\CompanyName;
use App\Services\Audit\AccountingAuditRecorder;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\CompanyPermissions;
use App\Support\Currency;
use App\Support\Mail\Recipients;
use App\Support\Security\IdentityConfirmation;
use App\Support\Storage\StorageDisks;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new class extends Component
{
    use WithFileUploads;

    public Company $companyModel;

    public string $companyName = '';

    public string $legalName = '';

    public string $companyRegistrationNumber = '';

    public string $lockDate = '';

    public string $lockMode = 'block';

    public string $lockPassword = '';

    public string $currencyCode = 'CAD';

    public int $fiscalYearStartMonth = 1;

    public string $timezone = 'UTC';

    public string $locale = 'en';

    public string $paperSize = 'letter';

    /** '' = follow each document's language (stored as null). */
    public string $moneyFormat = '';

    public bool $autoApplyCustomerCredits = false;

    /** The organization's AI master switch; the three AI opt-ins below it only count while it is on. */
    public bool $aiFeatures = true;

    public bool $insightsAiNarration = false;

    public bool $bankImportAi = false;

    public bool $agenticWrites = false;

    public bool $allowTransactionDeletion = true;

    public bool $warnDuplicateBillNo = true;

    public string $chequeOffsetX = '';

    public string $chequeOffsetY = '';

    public bool $requireTwoFactor = false;

    public bool $featuresEmployees = true;

    public bool $featuresPayroll = false;

    /** The member confirms payroll is experimental; required only by the save that turns payroll on. */
    public bool $payrollExperimentalAcknowledged = false;

    public float $qhsfRatePct = 0.0;

    public float $cnesstRatePct = 0.0;

    public bool $wsdrfApplicable = false;

    public bool $featuresInventory = true;

    public bool $featuresFixedAssets = true;

    public bool $featuresEstimates = true;

    public bool $featuresSalesOrders = true;

    public bool $featuresPurchaseOrders = true;

    public bool $featuresRecurringInvoices = true;

    public bool $featuresRecurringBills = true;

    public bool $featuresClasses = false;

    public bool $featuresLocations = false;

    public bool $businessUse = false;

    public bool $featuresBudgets = true;

    public bool $featuresMembership = false;

    public bool $featuresFundraising = false;

    public string $organizationType = '';

    public string $legalStructure = '';

    public string $charityRegistrationNumber = '';

    public string $contributionMethod = '';

    public bool $featuresFunds = false;

    public string $region = '';

    public string $addressLine1 = '';

    public string $addressCity = '';

    public string $phone = '';

    public string $website = '';

    public string $email = '';

    /** The organization's other addresses, separated by commas. */
    public string $additionalEmails = '';

    /** With the main address, well inside what one message may go to (Recipients::MAX). */
    private const MAX_ADDITIONAL_EMAILS = 4;

    public string $brandName = '';

    public string $brandInitials = '';

    public string $brandTextColor = '#ffffff';

    public string $brandBackgroundColor = '#18181b';

    public $logo = null;

    public bool $removeLogo = false;

    public $documentLogo = null;

    public bool $removeDocumentLogo = false;

    public int $documentLogoMaxHeight = 64;

    public array $companyData = [];

    #[Locked]
    public int $memberCount = 0;

    #[Locked]
    public int $invitationCount = 0;

    public bool $isCurrentCompany = false;

    public function mount(Company $company): void
    {
        $this->companyModel = $company;
        $this->companyName = $company->name;
        $this->legalName = (string) ($company->legal_name ?? '');
        $this->companyRegistrationNumber = (string) ($company->company_registration_number ?? '');
        $this->lockDate = $company->lock_date?->toDateString() ?? '';
        $this->lockMode = $company->lockMode()->value;
        $this->currencyCode = $company->currency_code;
        $this->fiscalYearStartMonth = $company->fiscal_year_start_month;
        $this->timezone = $company->timezone ?: 'UTC';
        $this->locale = $company->locale ?: 'en';
        $this->paperSize = $company->paperSize()->value;
        $this->moneyFormat = $company->money_format->value ?? '';
        $this->autoApplyCustomerCredits = (bool) $company->auto_apply_customer_credits;
        // The saved choices, not what is in effect: with AI features off they
        // stay as they were, ready for when the switch goes back on.
        $this->aiFeatures = $company->aiFeaturesEnabled();
        $this->insightsAiNarration = $company->insightsAiNarrationOptedIn();
        $this->bankImportAi = $company->bankImportAiOptedIn();
        $this->agenticWrites = $company->agenticWritesOptedIn();
        $this->allowTransactionDeletion = $company->allowsTransactionDeletion();
        $this->businessUse = $company->tracksBusinessUse();
        $this->warnDuplicateBillNo = (bool) $company->warn_duplicate_bill_no;
        $this->chequeOffsetX = $company->cheque_offset_x !== null ? (string) $company->cheque_offset_x : '';
        $this->chequeOffsetY = $company->cheque_offset_y !== null ? (string) $company->cheque_offset_y : '';
        $this->requireTwoFactor = (bool) $company->require_two_factor;
        $this->featuresEmployees = (bool) $company->features_employees;
        $this->featuresPayroll = (bool) $company->features_payroll;
        $this->qhsfRatePct = (int) $company->qhsf_rate_bp / 100;
        $this->cnesstRatePct = (int) $company->cnesst_rate_bp / 100;
        $this->wsdrfApplicable = (bool) $company->wsdrf_applicable;
        $this->featuresInventory = (bool) $company->features_inventory;
        $this->featuresFixedAssets = (bool) $company->features_fixed_assets;
        $this->featuresEstimates = (bool) $company->features_estimates;
        $this->featuresSalesOrders = (bool) $company->features_sales_orders;
        $this->featuresPurchaseOrders = (bool) $company->features_purchase_orders;
        $this->featuresRecurringInvoices = (bool) $company->features_recurring_invoices;
        $this->featuresRecurringBills = (bool) $company->features_recurring_bills;
        $this->featuresClasses = (bool) $company->features_classes;
        $this->featuresLocations = (bool) $company->features_locations;
        $this->featuresBudgets = (bool) $company->features_budgets;
        $this->featuresMembership = (bool) $company->features_membership;
        $this->featuresFundraising = (bool) $company->features_fundraising;
        $this->organizationType = $company->organization_type?->value ?? '';
        $this->legalStructure = $company->legal_structure?->value ?? '';
        $this->charityRegistrationNumber = (string) ($company->charity_registration_number ?? '');
        $this->contributionMethod = $company->contribution_method?->value ?? '';
        $this->featuresFunds = (bool) $company->features_funds;
        $this->region = (string) ($company->address_region ?? '');
        $this->addressLine1 = (string) ($company->address_line1 ?? '');
        $this->addressCity = (string) ($company->address_city ?? '');
        $this->phone = (string) ($company->phone ?? '');
        $this->website = (string) ($company->website ?? '');
        $this->email = (string) ($company->email ?? '');
        $this->additionalEmails = implode(', ', $company->additional_emails ?? []);
        $this->documentLogoMaxHeight = (int) ($company->document_logo_max_height ?: 64);
        $this->brandName = (string) ($company->brand_name ?? '');
        $this->brandInitials = (string) ($company->brand_initials ?? '');
        $this->brandTextColor = $company->brand_text_color ?: '#ffffff';
        $this->brandBackgroundColor = $company->brand_background_color ?: '#18181b';

        $this->populateCompanyData();
    }

    /**
     * Whether saving now would turn on payroll while it is experimental: the
     * switch is on, but the organization doesn't have payroll yet (through its
     * own flag or the site admin's override). Only then is the member asked
     * to confirm they understand payroll is experimental.
     */
    public function turnsOnExperimentalPayroll(): bool
    {
        return Section::Payroll->isExperimental()
            && $this->featuresPayroll
            && $this->companyModel->jurisdiction === Country::Canada
            && ! $this->companyModel->usesPayroll();
    }

    /**
     * The property is named after the model; people read "organization".
     *
     * @return array<string, string>
     */
    protected function validationAttributes(): array
    {
        return ['companyName' => __('organization name')];
    }

    public function updateCompany(): void
    {
        Gate::authorize('update', $this->companyModel);

        $jurisdiction = $this->companyModel->jurisdiction;
        $regions = $jurisdiction->regions();

        $rules = [
            'companyName' => ['required', 'string', 'max:255', new CompanyName],
            'legalName' => ['nullable', 'string', 'max:255'],
            'companyRegistrationNumber' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9 ]+$/'],
            'currencyCode' => ['required', 'string', Rule::in(array_keys($this->currencyOptions()))],
            'fiscalYearStartMonth' => ['required', 'integer', 'between:1,12'],
            'timezone' => ['required', 'string', Rule::in(timezone_identifiers_list())],
            'locale' => ['required', 'string', Rule::in(\App\Support\Locales::codes())],
            'paperSize' => ['required', Rule::enum(PaperSize::class)],
            'moneyFormat' => ['nullable', Rule::enum(MoneyFormat::class)],
            'autoApplyCustomerCredits' => ['boolean'],
            'requireTwoFactor' => ['boolean'],
            'featuresEmployees' => ['boolean'],
            'featuresInventory' => ['boolean'],
            'featuresFixedAssets' => ['boolean'],
            'featuresEstimates' => ['boolean'],
            'featuresSalesOrders' => ['boolean'],
            'featuresPurchaseOrders' => ['boolean'],
            'featuresRecurringInvoices' => ['boolean'],
            'featuresRecurringBills' => ['boolean'],
            'featuresClasses' => ['boolean'],
            'featuresLocations' => ['boolean'],
            'businessUse' => ['boolean'],
            'featuresBudgets' => ['boolean'],
            'featuresMembership' => ['boolean'],
            'featuresFundraising' => ['boolean'],
            'warnDuplicateBillNo' => ['boolean'],
            'chequeOffsetX' => ['nullable', 'numeric', 'between:-999,999'],
            'chequeOffsetY' => ['nullable', 'numeric', 'between:-999,999'],
            'addressLine1' => ['nullable', 'string', 'max:255'],
            'addressCity' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'string', 'max:255', 'url'],
            'email' => ['nullable', 'email', 'max:255'],
            'additionalEmails' => ['nullable', 'string', 'max:1000'],
            'brandName' => ['nullable', 'string', 'max:255'],
            'brandInitials' => ['nullable', 'string', 'max:4'],
            'brandTextColor' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'brandBackgroundColor' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'logo' => ['nullable', 'image', 'max:2048'],
            'documentLogo' => ['nullable', 'image', 'max:2048'],
            'documentLogoMaxHeight' => ['integer', 'min:24', 'max:160'],
        ];

        // The organization type is set once — offered only while it has no value,
        // immutable afterwards (it drives CRA filing guidance and equity labels).
        if ($this->companyModel->organization_type === null) {
            $rules['organizationType'] = ['nullable', Rule::in(array_column(OrganizationType::options($jurisdiction), 'value'))];
        }

        if ($this->companyModel->organization_type?->isNonProfit()) {
            $rules['legalStructure'] = ['nullable', Rule::enum(LegalStructure::class)];
            $rules['contributionMethod'] = ['nullable', Rule::enum(ContributionMethod::class)];
            $rules['charityRegistrationNumber'] = ['nullable', 'string', 'max:32', 'regex:/^\d{9}RR\d{4}$/'];
            $rules['featuresFunds'] = ['boolean'];
        }

        // Payroll is Canada-only.
        if ($jurisdiction === Country::Canada) {
            $rules['featuresPayroll'] = ['boolean'];
            $rules['qhsfRatePct'] = ['numeric', 'min:0', 'max:100'];
            $rules['cnesstRatePct'] = ['numeric', 'min:0', 'max:100'];
            $rules['wsdrfApplicable'] = ['boolean'];

            // Turning experimental payroll on needs the member's confirmation.
            // An organization that already has payroll (its own flag or the
            // site admin's override) is never asked.
            if ($this->turnsOnExperimentalPayroll()) {
                $rules['payrollExperimentalAcknowledged'] = ['accepted'];
            }
        }

        $rules['region'] = $regions !== []
            ? ['nullable', Rule::in(array_keys($regions))]
            : ['nullable', 'string', 'max:100'];

        $validated = $this->validate($rules, [
            'payrollExperimentalAcknowledged.accepted' => __('Confirm that you understand payroll is experimental before turning it on.'),
        ]);

        // Any address that is also the main one is dropped, not stored twice.
        $additionalEmails = array_values(array_filter(
            Recipients::parse($validated['additionalEmails'] ?? '', 'additionalEmails'),
            fn (string $address): bool => mb_strtolower($address) !== mb_strtolower(trim((string) ($validated['email'] ?? ''))),
        ));

        if (count($additionalEmails) > self::MAX_ADDITIONAL_EMAILS) {
            throw ValidationException::withMessages(['additionalEmails' => __('Enter at most :max additional addresses.', ['max' => self::MAX_ADDITIONAL_EMAILS])]);
        }

        $company = DB::transaction(function () use ($validated, $additionalEmails) {
            $company = Company::whereKey($this->companyModel->id)->lockForUpdate()->firstOrFail();

            $attributes = [
                'name' => $validated['companyName'],
                'legal_name' => filled($validated['legalName'] ?? null) ? trim($validated['legalName']) : null,
                'company_registration_number' => $this->companyModel->jurisdiction->companyRegistrationNumberLabel() !== null
                    ? $this->companyModel->jurisdiction->normalizeCompanyRegistrationNumber($validated['companyRegistrationNumber'] ?? null)
                    : $company->company_registration_number,
                'currency_code' => strtoupper($validated['currencyCode']),
                'fiscal_year_start_month' => $validated['fiscalYearStartMonth'],
                'timezone' => $validated['timezone'],
                'locale' => $validated['locale'],
                'paper_size' => $validated['paperSize'],
                'money_format' => ($validated['moneyFormat'] ?? '') ?: null,
                'auto_apply_customer_credits' => (bool) ($validated['autoApplyCustomerCredits'] ?? false),
                'warn_duplicate_bill_no' => (bool) ($validated['warnDuplicateBillNo'] ?? false),
                'cheque_offset_x' => ($validated['chequeOffsetX'] ?? '') !== '' ? (float) $validated['chequeOffsetX'] : null,
                'cheque_offset_y' => ($validated['chequeOffsetY'] ?? '') !== '' ? (float) $validated['chequeOffsetY'] : null,
                'require_two_factor' => (bool) ($validated['requireTwoFactor'] ?? false),
                'features_employees' => (bool) ($validated['featuresEmployees'] ?? false),
                'features_inventory' => (bool) ($validated['featuresInventory'] ?? false),
                'features_fixed_assets' => (bool) ($validated['featuresFixedAssets'] ?? false),
                'features_estimates' => (bool) ($validated['featuresEstimates'] ?? false),
                'features_sales_orders' => (bool) ($validated['featuresSalesOrders'] ?? false),
                'features_purchase_orders' => (bool) ($validated['featuresPurchaseOrders'] ?? false),
                'features_recurring_invoices' => (bool) ($validated['featuresRecurringInvoices'] ?? false),
                'features_recurring_bills' => (bool) ($validated['featuresRecurringBills'] ?? false),
                'features_classes' => (bool) ($validated['featuresClasses'] ?? false),
                'features_locations' => (bool) ($validated['featuresLocations'] ?? false),
                'features_budgets' => (bool) ($validated['featuresBudgets'] ?? false),
                'features_membership' => (bool) ($validated['featuresMembership'] ?? false),
                'features_fundraising' => (bool) ($validated['featuresFundraising'] ?? false),
                'address_region' => $validated['region'] ?: null,
                'address_line1' => filled($validated['addressLine1'] ?? null) ? $validated['addressLine1'] : null,
                'address_city' => filled($validated['addressCity'] ?? null) ? $validated['addressCity'] : null,
                'phone' => filled($validated['phone'] ?? null) ? $validated['phone'] : null,
                'website' => filled($validated['website'] ?? null) ? $validated['website'] : null,
                'email' => filled($validated['email'] ?? null) ? $validated['email'] : null,
                'additional_emails' => $additionalEmails ?: null,
                'document_logo_max_height' => (int) ($validated['documentLogoMaxHeight'] ?? 64),
                'brand_name' => filled($validated['brandName'] ?? null) ? $validated['brandName'] : null,
                'brand_initials' => filled($validated['brandInitials'] ?? null) ? mb_strtoupper($validated['brandInitials']) : null,
                'brand_text_color' => $validated['brandTextColor'] ?: null,
                'brand_background_color' => $validated['brandBackgroundColor'] ?: null,
            ];

            // Re-checked against the freshly locked row so two concurrent saves
            // can't both set the once-only organization type.
            if ($company->organization_type === null && ($validated['organizationType'] ?? '') !== '') {
                $attributes['organization_type'] = $validated['organizationType'];
            }

            if ($this->companyModel->organization_type?->isNonProfit()) {
                $attributes['legal_structure'] = ($validated['legalStructure'] ?? '') ?: null;
                $attributes['contribution_method'] = ($validated['contributionMethod'] ?? '') ?: null;
                $attributes['charity_registration_number'] = filled($validated['charityRegistrationNumber'] ?? null)
                    ? $validated['charityRegistrationNumber']
                    : null;
                $attributes['features_funds'] = (bool) ($validated['featuresFunds'] ?? false);
            }

            if ($this->companyModel->jurisdiction === Country::Canada) {
                $attributes['features_payroll'] = (bool) ($validated['featuresPayroll'] ?? false);
                $attributes['qhsf_rate_bp'] = (int) round((float) ($validated['qhsfRatePct'] ?? 0) * 100);
                $attributes['cnesst_rate_bp'] = (int) round((float) ($validated['cnesstRatePct'] ?? 0) * 100);
                $attributes['wsdrf_applicable'] = (bool) ($validated['wsdrfApplicable'] ?? false);
            }

            $logoDisk = StorageDisks::logos();

            if ($this->logo instanceof TemporaryUploadedFile) {
                if ($company->logo_path) {
                    $company->deleteLogoFile($company->logo_path);
                }

                $attributes['logo_path'] = $this->logo->store('company-logos', $logoDisk);
            } elseif ($this->removeLogo && $company->logo_path) {
                $company->deleteLogoFile($company->logo_path);
                $attributes['logo_path'] = null;
            }

            if ($this->documentLogo instanceof TemporaryUploadedFile) {
                if ($company->document_logo_path) {
                    $company->deleteLogoFile($company->document_logo_path);
                }

                $attributes['document_logo_path'] = $this->documentLogo->store('company-logos', $logoDisk);
            } elseif ($this->removeDocumentLogo && $company->document_logo_path) {
                $company->deleteLogoFile($company->document_logo_path);
                $attributes['document_logo_path'] = null;
            }

            $company->update($attributes);
            $company->setBusinessUseTracking((bool) ($validated['businessUse'] ?? false));

            return $company;
        });

        $this->companyModel = $company;
        $this->logo = null;
        $this->removeLogo = false;
        $this->documentLogo = null;
        $this->removeDocumentLogo = false;

        // Seed the default General Fund the first time fund accounting is enabled.
        if ($company->tracksFunds()) {
            app(EnsureDefaultFund::class)->handle($company);
        }

        // Backfill donation/grant revenue + deferred liability accounts when the
        // fundraising module is enabled on a company that lacks them.
        if ($company->tracksFundraising()) {
            app(EnsureFundraisingAccounts::class)->handle($company);
        }

        // The setup wizard leaves out the account reimbursements are owed on
        // while Employees is off.
        if ($company->features_employees) {
            app(EnsureReimbursementAccount::class)->handle($company);
        }

        // Backfill the system payroll accounts when payroll is enabled on a
        // company created before payroll existed.
        if ($company->usesPayroll()) {
            app(EnsurePayrollAccounts::class)->handle($company);
        }

        // Backfill the Inventory Asset + COGS accounts (and wire the company
        // defaults) when inventory is enabled on a company that was created
        // without it.
        if ($company->usesInventory()) {
            app(EnsureInventoryAccounts::class)->handle($company);
        }

        $this->populateCompanyData();

        Flux::toast(variant: 'success', text: __('Organization updated.'));

        $this->redirectRoute('companies.edit', ['company' => $this->companyModel->fresh()->slug], navigate: true);
    }

    /**
     * Re-arm the dashboard getting-started tips: enable, clear every checkmark,
     * and un-dismiss so the full tour shows again from the first tip. Owner/Admin
     * only, gated by the same `update` policy as the company form.
     */
    public function restartOnboarding(): void
    {
        Gate::authorize('update', $this->companyModel);

        $this->companyModel->setOnboardingState(['enabled' => true, 'completed' => [], 'dismissed' => false]);

        Flux::toast(variant: 'success', text: __('Getting-started tips will show on the dashboard.'));
    }

    /**
     * Instant-save toggle for the organization's AI master switch. Off stops
     * every AI feature for this organization and refuses MCP connections,
     * whatever the switches below it say; their saved choices are kept and
     * apply again once it is back on. Owner/Admin only, gated by the same
     * `update` policy as the company form; every change is written to the
     * security log.
     */
    public function updatedAiFeatures(bool $value): void
    {
        Gate::authorize('update', $this->companyModel);

        $previous = $this->companyModel->aiFeaturesEnabled();
        $this->companyModel->setAiState(['enabled' => $value]);

        if ($previous !== $value) {
            app(SecurityLogRecorder::class)->record(
                SecurityEvent::AiFeaturesSettingChanged,
                Auth::user(),
                metadata: ['from' => $previous, 'to' => $value],
                company: $this->companyModel,
            );
        }

        Flux::toast(variant: 'success', text: $value
            ? __('AI features are on for this organization.')
            : __('AI features are off for this organization.'));
    }

    /**
     * Whether an AI opt-in must be refused because the organization's AI
     * features are off, saying so when it is. The page renders those switches
     * disabled then; this is the same rule for a request that sets one anyway.
     * Turning a switch off is always allowed.
     */
    private function refusesAiOptIn(bool $value): bool
    {
        if (! $value || $this->companyModel->aiFeaturesEnabled()) {
            return false;
        }

        Flux::toast(variant: 'warning', text: __('Turn on AI features for this organization first.'));

        return true;
    }

    /**
     * Instant-save toggle for AI-phrased daily insights — the per-company
     * opt-in half of the double gate (the operator half is
     * config('insights.ai.enabled') + an Anthropic key). Owner/Admin only,
     * gated by the same `update` policy as the company form.
     */
    public function updatedInsightsAiNarration(bool $value): void
    {
        Gate::authorize('update', $this->companyModel);

        if ($this->refusesAiOptIn($value)) {
            $this->insightsAiNarration = $this->companyModel->insightsAiNarrationOptedIn();

            return;
        }

        $this->companyModel->setInsightsState(['ai_narration' => $value]);

        Flux::toast(variant: 'success', text: __('Daily insight preference saved.'));
    }

    /**
     * Instant-save toggle for AI help with bank-statement import — the
     * per-company opt-in half of the double gate (the operator half is
     * config('banking.statement_import.ai.enabled') + an Anthropic key).
     * Owner/Admin only, gated by the same `update` policy as the company form.
     */
    public function updatedBankImportAi(bool $value): void
    {
        Gate::authorize('update', $this->companyModel);

        if ($this->refusesAiOptIn($value)) {
            $this->bankImportAi = $this->companyModel->bankImportAiOptedIn();

            return;
        }

        $this->companyModel->setBankingState(['ai_import' => $value]);

        Flux::toast(variant: 'success', text: __('Bank import preference saved.'));
    }

    /**
     * Instant-save toggle for agentic (write-enabled) MCP — the per-company
     * opt-in half of the double gate (the operator half is
     * config('mcp.write_enabled'); see ProposesWrites::requireAgenticWritesEnabled()).
     * Owner/Admin only, gated by the same `update` policy as the company form.
     * While the operator switch is off the UI renders the switch disabled, and
     * this guard refuses to persist an opt-in so the flag can never be armed
     * ahead of the operator; opting *out* is always allowed.
     */
    public function updatedAgenticWrites(bool $value): void
    {
        Gate::authorize('update', $this->companyModel);

        if ($value && ! (bool) config('mcp.write_enabled', false)) {
            $this->agenticWrites = $this->companyModel->agenticWritesOptedIn();

            Flux::toast(variant: 'warning', text: __('The site operator has not enabled AI assistant writes on this server.'));

            return;
        }

        if ($this->refusesAiOptIn($value)) {
            $this->agenticWrites = $this->companyModel->agenticWritesOptedIn();

            return;
        }

        $this->companyModel->setMcpState(['agentic_writes' => $value]);

        Flux::toast(variant: 'success', text: __('AI assistant write preference saved.'));
    }

    /**
     * Instant-save toggle for deleting posted and voided transactions (drafts
     * can always be deleted). Owner/Admin only, gated by the same `update`
     * policy as the company form; every change is written to the audit log.
     */
    public function updatedAllowTransactionDeletion(bool $value): void
    {
        Gate::authorize('update', $this->companyModel);

        $previous = $this->companyModel->allowsTransactionDeletion();
        $this->companyModel->setTransactionDeletionAllowed($value);

        if ($previous !== $value) {
            app(AccountingAuditRecorder::class)->record(
                (int) $this->companyModel->id,
                AuditAction::TransactionDeletionSettingChanged,
                $this->companyModel,
                ['from' => $previous, 'to' => $value],
            );
        }

        Flux::toast(variant: 'success', text: __('Delete preference saved.'));
    }

    /**
     * Lock the books through a date (or clear the lock). Owner/Admin only — gated by
     * the same `update` policy as the company form — and guarded by re-entering the
     * actor's account password. Every change is written to the accounting audit log.
     */
    public function confirmLockDate(): void
    {
        abort_unless(Auth::user()->permissions($this->companyModel)->allows(Activity::ClosingDate, PermissionAction::Modify), 403);

        $validated = $this->validate(
            [
                'lockDate' => ['nullable', 'date'],
                'lockMode' => ['required', Rule::enum(PeriodLockMode::class)],
                'lockPassword' => [Rule::requiredIf(! IdentityConfirmation::usesProvider(Auth::user())), 'string'],
            ],
            attributes: [
                'lockDate' => __('lock date'),
                'lockMode' => __('lock behaviour'),
                'lockPassword' => __('password'),
            ],
        );

        if (! IdentityConfirmation::passes(Auth::user(), $this->lockPassword)) {
            throw ValidationException::withMessages([
                'lockPassword' => IdentityConfirmation::refusal(Auth::user()),
            ]);
        }

        $newLock = $validated['lockDate'] ?: null;
        $newMode = PeriodLockMode::from($validated['lockMode']);
        $previousLock = $this->companyModel->lock_date?->toDateString();
        $previousMode = $this->companyModel->lockMode();

        $company = DB::transaction(function () use ($newLock, $newMode) {
            $company = Company::whereKey($this->companyModel->id)->lockForUpdate()->firstOrFail();
            $company->update(['lock_date' => $newLock, 'lock_mode' => $newMode]);

            return $company;
        });

        $this->companyModel = $company;

        app(AccountingAuditRecorder::class)->record(
            (int) $company->id,
            AuditAction::PeriodLockChanged,
            $company,
            [
                'from' => $previousLock,
                'to' => $newLock,
                'mode_from' => $previousMode->value,
                'mode_to' => $newMode->value,
            ],
        );

        $this->lockPassword = '';
        $this->lockDate = $newLock ?? '';
        $this->lockMode = $newMode->value;
        $this->populateCompanyData();
        Flux::modal('lock-period')->close();

        Flux::toast(variant: 'success', text: $newLock !== null
            ? __('Books locked through :date.', ['date' => $newLock])
            : __('Period lock removed.'));
    }

    /**
     * Home currencies the picker offers: the two-decimal currencies Money
     * supports, plus the company's own code if it was saved before that rule,
     * so the page can still be saved without silently changing it.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function currencyOptions(): array
    {
        $options = collect(Currency::selectable())
            ->map(fn (string $label, string $code): string => $code.' — '.Currency::name($code))
            ->all();
        $current = mb_strtoupper((string) $this->companyModel->currency_code);

        if ($current !== '' && ! isset($options[$current])) {
            $options[$current] = $current.' — '.__('not supported');
        }

        return $options;
    }


    private function populateCompanyData(): void
    {
        $user = Auth::user();

        $company = $this->companyModel->fresh();

        $this->companyData = [
            'id' => $company->id,
            'name' => $company->name,
            'slug' => $company->slug,
            'is_personal' => $company->is_personal,
        ];

        // Counts only: every public property reaches the browser of anyone who
        // can open this page, and who is listed is for Users and roles, which
        // checks permission. An invitation's code is a secret.
        $this->memberCount = $company->members()->count();
        $this->invitationCount = $company->invitations()->whereNull('accepted_at')->count();

        $this->isCurrentCompany = $user->isCurrentCompany($company);
    }

    public function render()
    {
        $companyName = $this->companyData['name'] ?? $this->companyModel->name;

        $title = $this->permissions->canUpdateCompany
            ? __('Edit :name', ['name' => $companyName])
            : __('View :name', ['name' => $companyName]);

        return $this->view()->title($title);
    }

    #[Computed]
    public function permissions(): CompanyPermissions
    {
        return Auth::user()->toCompanyPermissions($this->companyModel);
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('Organizations') }}</flux:heading>

    <x-pages::settings.layout :heading="__('Organizations')" :subheading="__('Manage your organization settings')">
        <div class="space-y-10">
            <div class="space-y-6">
                @if ($this->permissions->canUpdateCompany)
                    <div class="space-y-4">
                        @php
                            $jurisdiction = $companyModel->jurisdiction;
                            $regionOptions = $jurisdiction->regions();
                        @endphp

                        <form wire:submit="updateCompany" class="space-y-6">
                            <flux:input wire:model="companyName" :label="__('Organization name')" required data-test="company-name-input" />

                            <flux:input wire:model="legalName" :label="__('Legal name')" :description="__('Registered legal name. Printed on documents when “Show legal name” is enabled in invoice settings, and used on donation tax receipts.')" data-test="company-legal-name-input" />

                            @if ($jurisdiction->companyRegistrationNumberLabel() !== null)
                                <flux:input
                                    wire:model="companyRegistrationNumber"
                                    :label="$jurisdiction->companyRegistrationNumberLabel()"
                                    :description="__('Your Companies House number (or Isle of Man Companies Registry number). Printed on invoices when set.')"
                                    data-test="company-registration-number-input"
                                />
                            @endif

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <flux:input wire:model="addressLine1" :label="__('Address')" data-test="company-address-input" />
                                <flux:input wire:model="addressCity" :label="__('City')" data-test="company-city-input" />
                            </div>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                @if ($regionOptions !== [])
                                    <flux:select wire:model="region" :label="$jurisdiction->regionLabel()" data-test="company-region-select">
                                        <flux:select.option value="">{{ __('—') }}</flux:select.option>
                                        @foreach ($regionOptions as $code => $name)
                                            <flux:select.option value="{{ $code }}">{{ \App\Support\Locales::name($name) }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                @else
                                    <flux:input wire:model="region" :label="$jurisdiction->regionLabel()" data-test="company-region-input" />
                                @endif

                                <flux:tooltip :content="__('Set at creation and cannot be changed.')">
                                    <div>
                                        <flux:input
                                            :value="$jurisdiction->label()"
                                            :label="__('Country')"
                                            disabled
                                            data-test="company-country-display"
                                        />
                                    </div>
                                </flux:tooltip>
                            </div>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <flux:input wire:model="phone" type="tel" :label="__('Telephone number')" data-test="company-phone-input" />
                                <flux:input wire:model="website" type="url" :label="__('Website')" placeholder="https://" data-test="company-website-input" />
                            </div>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <flux:input wire:model="email" type="email" :label="__('Email address')" :description="__('Shown on printed documents when the email field is enabled.')" data-test="company-email-input" />
                                <flux:input wire:model="additionalEmails" :label="__('Additional email addresses')" :description="__('Up to :max more, separated by commas. “CC my business email” copies them too; they aren’t printed on documents.', ['max' => self::MAX_ADDITIONAL_EMAILS])" data-test="company-additional-emails-input" />
                            </div>

                            <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                <flux:select wire:model="currencyCode" :label="__('Currency')" required data-test="company-currency-input">
                                    @foreach ($this->currencyOptions as $code => $currencyLabel)
                                        <flux:select.option value="{{ $code }}">{{ $currencyLabel }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:select wire:model="fiscalYearStartMonth" :label="__('Fiscal year start month')" required data-test="company-fiscal-month-input">
                                    @foreach (range(1, 12) as $monthNumber)
                                        <flux:select.option value="{{ $monthNumber }}">{{ $monthNumber }} — {{ \Carbon\CarbonImmutable::create(null, $monthNumber, 1)->translatedFormat('F') }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            </div>

                            @php
                                $timezoneOptions = \App\Models\Company::timezoneOptions();
                            @endphp
                            <flux:select
                                wire:model="locale"
                                :label="__('Document language')"
                                :description="__('Default language for invoices, reports, invoice emails, and the customer payment portal. A customer can override this on their profile.')"
                                required
                                data-test="company-locale-select"
                            >
                                @foreach (\App\Support\Locales::options() as $code => $label)
                                    <flux:select.option :value="$code">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:select
                                wire:model="paperSize"
                                :label="__('Paper size')"
                                :description="__('Page size for invoices, statements, reports and other PDFs. Cheques and government slips keep their own form size.')"
                                required
                                data-test="company-paper-size-select"
                            >
                                @foreach (PaperSize::options() as $value => $label)
                                    <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:select
                                wire:model="moneyFormat"
                                :label="__('Money format')"
                                :description="__('How amounts print on invoices, statements, reports, other PDFs and customer emails. Automatic follows each document’s language: 1 234,56 $ in French, $1,234.56 in English. Screens keep 1,234.56.')"
                                data-test="company-money-format-select"
                            >
                                <flux:select.option value="">{{ __('Automatic (follows the document language)') }}</flux:select.option>
                                @foreach (MoneyFormat::options(\App\Support\Currency::symbol((string) $currencyCode)) as $value => $example)
                                    <flux:select.option :value="$value">{{ $example }}</flux:select.option>
                                @endforeach
                            </flux:select>

                            <flux:select
                                wire:model="timezone"
                                :label="__('Timezone')"
                                :description="__('Transaction dates default to today in this timezone, so a late-evening entry posts on the correct local day. Only affects the default date for new transactions and reports — existing entries are unchanged.')"
                                required
                                data-test="company-timezone-select"
                            >
                                @foreach ($timezoneOptions as $label => $identifier)
                                    <flux:select.option value="{{ $identifier }}">{{ $label }}</flux:select.option>
                                @endforeach
                                @unless (in_array($timezone, $timezoneOptions, true))
                                    <flux:select.option value="{{ $timezone }}">{{ $timezone }}</flux:select.option>
                                @endunless
                            </flux:select>

                            <flux:switch
                                wire:model="autoApplyCustomerCredits"
                                :label="__('Auto-apply customer credits on invoice post')"
                                :description="__('When a new invoice is posted, automatically consume oldest unapplied customer receipts to pay it down.')"
                                data-test="company-auto-apply-credits-input"
                            />

                            <flux:switch
                                wire:model="warnDuplicateBillNo"
                                :label="__('Warn if duplicate bill number is used')"
                                :description="__('When entering a bill, warn if this supplier already has a bill with the same reference number. You can still save it.')"
                                data-test="company-warn-duplicate-bill-input"
                            />

                            <div class="flex items-start justify-between gap-4 rounded-lg border border-border p-4">
                                <div>
                                    <flux:heading size="sm">{{ __('Getting-started tips') }}</flux:heading>
                                    <flux:subheading>{{ __('Show the dashboard tips that help new users customize and get the most out of the app. Starts the tour again from the first tip.') }}</flux:subheading>
                                </div>
                                <flux:button
                                    size="sm"
                                    variant="ghost"
                                    icon="light-bulb"
                                    wire:click="restartOnboarding"
                                    class="shrink-0"
                                    data-test="company-show-onboarding-tips"
                                >
                                    {{ __('Show tips') }}
                                </flux:button>
                            </div>

                            @php
                                $aiLocked = ! app(\App\Support\Security\SensitiveFeatureGate::class)->allows(\App\Enums\SensitiveFeature::Ai, $companyModel, auth()->user());
                                // With AI features off an opt-in can't be turned on; one already on can still be turned off.
                                $aiOff = ! $aiFeatures;
                                $aiOptInBlocked = $aiLocked || $aiOff;
                            @endphp

                            {{-- Always shown: even with no AI configured on the server, it decides whether AI assistants may connect over MCP. --}}
                            <div class="space-y-3 rounded-lg border border-border p-4" data-test="company-ai-features-section">
                                <div>
                                    <flux:heading size="sm">{{ __('AI features') }}</flux:heading>
                                    <flux:subheading>{{ __('One switch for everything AI in this organization: AI-written daily insights, receipt reading and category suggestions, AI help with bank statements, and AI assistants connected over MCP.') }}</flux:subheading>
                                </div>
                                <flux:switch
                                    wire:model.live="aiFeatures"
                                    :label="__('Allow AI features')"
                                    :description="__('When off, LineLedger sends nothing from this organization to an AI service, and AI assistants cannot connect to it over MCP. Your other AI choices are kept and apply again when you turn this back on.')"
                                    data-test="company-ai-features-input"
                                />
                            </div>

                            {{-- The addresses to paste into an assistant's custom connector (ConnectorUrls; /docs/mcp walks through it). --}}
                            <div class="space-y-3 rounded-lg border border-border p-4" data-test="company-mcp-connect-section">
                                <div>
                                    <flux:heading size="sm">{{ __('Connect an AI assistant') }}</flux:heading>
                                    <flux:subheading>{{ __('Copy the server URL into your assistant\'s custom connector — in Claude, Explore → Plugins → Add → Add custom connector — and sign in with your LineLedger account when it asks.') }}</flux:subheading>
                                </div>
                                @if ($aiOff)
                                    <flux:text class="text-sm text-muted-foreground" data-test="company-mcp-connect-ai-off">{{ __('AI assistants cannot connect while AI features are off for this organization. Turn on Allow AI features to see the server URL.') }}</flux:text>
                                @else
                                    <flux:input
                                        readonly
                                        copyable
                                        :label="__('Server URL (questions about your books, read-only)')"
                                        :value="\App\Support\Mcp\ConnectorUrls::questions($companyModel)"
                                        data-test="company-mcp-questions-url"
                                    />
                                    @if ((bool) config('mcp.write_enabled', false) && $agenticWrites)
                                        <flux:input
                                            readonly
                                            copyable
                                            :label="__('Server URL (drafts documents you confirm)')"
                                            :value="\App\Support\Mcp\ConnectorUrls::actions($companyModel)"
                                            data-test="company-mcp-actions-url"
                                        />
                                    @endif
                                @endif
                                <flux:text class="text-sm">
                                    <a class="underline" href="{{ route('docs.mcp') }}" wire:navigate>{{ __('Step-by-step setup for Claude and other assistants') }}</a>
                                </flux:text>
                            </div>

                            @if (config('insights.ai.enabled') && config('services.anthropic.key'))
                                <div class="space-y-3 rounded-lg border border-border p-4">
                                    <div>
                                        <flux:heading size="sm">{{ __('Daily insight') }}</flux:heading>
                                        <flux:subheading>{{ __('A short note appears on your dashboard each day — an overdue-invoice nudge, a record month, an upcoming deadline. Choose whether AI writes the wording.') }}</flux:subheading>
                                    </div>
                                    <flux:switch
                                        wire:model.live="insightsAiNarration"
                                        :label="__('Write my daily insight with AI')"
                                        :description="__('Sends only summarized totals — never customer names, transaction details, or descriptions — to Anthropic to write your daily insight. When off, insights still appear using LineLedger\'s built-in wording.')"
                                        :disabled="$aiOptInBlocked && ! $insightsAiNarration"
                                        data-test="company-insights-ai-input"
                                    />
                                    @if ($aiOff)
                                        <flux:text class="text-sm text-muted-foreground" data-test="company-insights-ai-off-note">{{ __('Not in effect while AI features are off for this organization.') }}</flux:text>
                                    @endif
                                    <x-two-factor-required :feature="\App\Enums\SensitiveFeature::Ai" :company="$companyModel" />
                                </div>
                            @endif

                            @if (config('banking.statement_import.ai.enabled') && config('services.anthropic.key'))
                                <div class="space-y-3 rounded-lg border border-border p-4" data-test="company-bank-import-ai-section">
                                    <div>
                                        <flux:heading size="sm">{{ __('Bank statement import') }}</flux:heading>
                                        <flux:subheading>{{ __('Statements are read on this server. AI can help with the ones it can\'t read on its own.') }}</flux:subheading>
                                    </div>
                                    <flux:switch
                                        wire:model.live="bankImportAi"
                                        :label="__('Use AI to read bank statements')"
                                        :description="__('Sends a few sample rows of a CSV whose columns aren\'t recognized, or a PDF statement whose text can\'t be read, to Anthropic. When off, you map the columns yourself, or upload a CSV or OFX export instead of the PDF.')"
                                        :disabled="$aiOptInBlocked && ! $bankImportAi"
                                        data-test="company-bank-import-ai-input"
                                    />
                                    @if ($aiOff)
                                        <flux:text class="text-sm text-muted-foreground" data-test="company-bank-import-ai-off-note">{{ __('Not in effect while AI features are off for this organization.') }}</flux:text>
                                    @endif
                                    <x-two-factor-required :feature="\App\Enums\SensitiveFeature::Ai" :company="$companyModel" />
                                </div>
                            @endif

                            @php
                                $mcpWritesOperatorEnabled = (bool) config('mcp.write_enabled', false);
                                $agenticWritesDisabled = ! $mcpWritesOperatorEnabled || ($aiOff && ! $agenticWrites);
                            @endphp
                            <div class="space-y-3 rounded-lg border border-border p-4" data-test="company-agentic-writes-section">
                                <div>
                                    <flux:heading size="sm">{{ __('AI assistant writes (MCP)') }}</flux:heading>
                                    <flux:subheading>{{ __('Let an AI assistant connected over MCP draft invoices, bills, expenses, and journal entries for this organization. The assistant can only propose a document; nothing is saved until the proposal is confirmed in a second, explicit step — it never writes directly.') }}</flux:subheading>
                                </div>
                                <flux:switch
                                    wire:model.live="agenticWrites"
                                    :label="__('Allow AI assistant writes')"
                                    :description="__('Applies to this organization only. The site operator must also turn on writes on the server (MCP_WRITE_ENABLED); both switches must be on before any proposal is accepted.')"
                                    :disabled="$agenticWritesDisabled"
                                    data-test="company-agentic-writes-input"
                                />
                                @if ($aiOff)
                                    <flux:text class="text-sm text-muted-foreground" data-test="company-agentic-writes-ai-off-note">{{ __('Not in effect while AI features are off for this organization.') }}</flux:text>
                                @endif
                                @unless ($mcpWritesOperatorEnabled)
                                    <flux:text class="text-sm text-muted-foreground" data-test="company-agentic-writes-operator-off">{{ __('The site operator has not enabled AI assistant writes on this server, so this switch cannot be turned on yet.') }}</flux:text>
                                @endunless
                            </div>

                            <div class="space-y-3 rounded-lg border border-border p-4" data-test="company-transaction-deletion-section">
                                <div>
                                    <flux:heading size="sm">{{ __('Deleting transactions') }}</flux:heading>
                                    <flux:subheading>{{ __('Members whose role includes Delete can remove a posted or voided transaction from the books and every report, as if it was never entered, as in QuickBooks Desktop. The audit log and the Voided/Deleted Transactions report keep a record of what was deleted, by whom and when. Drafts can always be deleted.') }}</flux:subheading>
                                </div>
                                <flux:switch
                                    wire:model.live="allowTransactionDeletion"
                                    :label="__('Allow deleting posted and voided transactions')"
                                    :description="__('Turn this off to keep void-only books, as some auditors prefer: posted transactions can then only be voided.')"
                                    data-test="company-transaction-deletion-input"
                                />
                            </div>

                            <div class="space-y-3 rounded-lg border border-border p-4">
                                <div>
                                    <flux:heading size="sm">{{ __('Cheque print alignment') }}</flux:heading>
                                    <flux:subheading>{{ __('Nudge printed cheque text to fit your printer or pre-printed stock (points; 1 pt = 1/72 in). Print a cheque, measure the drift, then adjust. Leave blank for the default.') }}</flux:subheading>
                                </div>
                                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                    <flux:input type="number" step="0.5" wire:model="chequeOffsetX" :label="__('Horizontal offset')" data-test="company-cheque-offset-x" />
                                    <flux:input type="number" step="0.5" wire:model="chequeOffsetY" :label="__('Vertical offset')" data-test="company-cheque-offset-y" />
                                </div>
                            </div>

                            <flux:switch
                                wire:model="requireTwoFactor"
                                :label="__('Require two-factor authentication for the owner and administrators')"
                                :description="__('The owner, and anyone whose roles include administrative permissions such as organization settings, the closing date, API keys, invitations, users or roles, must enable two-factor authentication before they can use this organization. They are prompted to set it up; everyone else is unaffected.')"
                                data-test="company-require-two-factor-input"
                            />

                            <div class="space-y-4 rounded-lg border border-border p-4">
                                <div>
                                    <flux:heading size="sm">{{ __('Features') }}</flux:heading>
                                    <flux:subheading>{{ __('Turn modules on or off. Disabled modules are hidden from the navigation.') }}</flux:subheading>
                                </div>

                                @if ($companyModel->sectionEnabled(Section::Employees))
                                    <flux:switch
                                        wire:model="featuresEmployees"
                                        :label="__('Employees')"
                                        :description="__('Track employees and reimbursements.')"
                                        data-test="company-features-employees-input"
                                    />
                                @endif

                                @if ($companyModel->jurisdiction === Country::Canada && $companyModel->sectionEnabled(Section::Payroll))
                                    {{-- Written out so the label can carry the Experimental badge (flux:switch's own label can't). --}}
                                    <flux:field variant="inline">
                                        <flux:switch wire:model.live="featuresPayroll" data-test="company-features-payroll-input" />
                                        <flux:label :badge="Section::Payroll->isExperimental() ? __('Experimental') : null">{{ __('Payroll') }}</flux:label>
                                        <flux:description>{{ __('Run Canadian payroll: pay employees, calculate CPP/EI/income tax, write cheques and prepare PD7A/T4/ROE.') }}</flux:description>
                                        <flux:error name="featuresPayroll" />
                                    </flux:field>

                                    @if ($this->turnsOnExperimentalPayroll())
                                        <flux:checkbox
                                            wire:model="payrollExperimentalAcknowledged"
                                            :label="__('I understand payroll is experimental and I will check its results before paying employees or filing.')"
                                            data-test="company-payroll-experimental-ack"
                                        />
                                    @endif
                                @endif

                                @if ($companyModel->sectionEnabled(Section::Inventory))
                                    <flux:switch
                                        wire:model="featuresInventory"
                                        :label="__('Inventory')"
                                        :description="__('Track stock on hand and inventory adjustments.')"
                                        data-test="company-features-inventory-input"
                                    />
                                @endif

                                <flux:switch
                                    wire:model="featuresFixedAssets"
                                    :label="__('Fixed assets')"
                                    :description="__('Track capital assets and depreciation.')"
                                    data-test="company-features-fixed-assets-input"
                                />

                                <flux:switch
                                    wire:model="featuresEstimates"
                                    :label="__('Estimates')"
                                    :description="__('Send customer estimates and convert them to invoices.')"
                                    data-test="company-features-estimates-input"
                                />

                                <flux:switch
                                    wire:model="featuresSalesOrders"
                                    :label="__('Sales orders')"
                                    :description="__('Track customer sales orders and fulfil them with invoices.')"
                                    data-test="company-features-sales-orders-input"
                                />

                                <flux:switch
                                    wire:model="featuresPurchaseOrders"
                                    :label="__('Purchase orders')"
                                    :description="__('Track vendor purchase orders and receive them with bills.')"
                                    data-test="company-features-purchase-orders-input"
                                />

                                <flux:switch
                                    wire:model="featuresRecurringInvoices"
                                    :label="__('Recurring invoices')"
                                    :description="__('Schedule recurring customer invoices.')"
                                    data-test="company-features-recurring-invoices-input"
                                />

                                <flux:switch
                                    wire:model="featuresRecurringBills"
                                    :label="__('Recurring bills')"
                                    :description="__('Schedule recurring vendor bills.')"
                                    data-test="company-features-recurring-bills-input"
                                />

                                <flux:switch
                                    wire:model="featuresClasses"
                                    :label="__('Classes')"
                                    :description="__('Tag transaction lines with a class to slice reports by segment.')"
                                    data-test="company-features-classes-input"
                                />

                                <flux:switch
                                    wire:model="featuresLocations"
                                    :label="__('Locations')"
                                    :description="__('Tag transaction lines with a location to slice reports by site.')"
                                    data-test="company-features-locations-input"
                                />

                                <flux:switch
                                    wire:model="businessUse"
                                    :label="__('Business use of expenses')"
                                    :description="__('For mixed-use costs such as a home phone used 60% for work. Expense accounts get a Business use %, and expenses, bills, cheques and reimbursements keep the full receipt but book only that share, with the sales-tax credits (ITCs) prorated the same way.')"
                                    data-test="company-features-business-use-input"
                                />

                                <flux:switch
                                    wire:model="featuresBudgets"
                                    :label="__('Budgets')"
                                    :description="__('Plan account-level budgets and compare them against actuals.')"
                                    data-test="company-features-budgets-input"
                                />

                                <flux:switch
                                    wire:model="featuresMembership"
                                    :label="__('Membership')"
                                    :description="__('Track members and membership levels, and bill recurring dues as invoices.')"
                                    data-test="company-features-membership-input"
                                />

                                @if ($companyModel->sectionEnabled(Section::Fundraising))
                                    <flux:switch
                                        wire:model="featuresFundraising"
                                        :label="__('Donations & grants')"
                                        :description="__('Record donation and grant income, track restricted funding, and issue donation receipts.')"
                                        data-test="company-features-fundraising-input"
                                    />
                                @endif
                            </div>

                            @if ($companyModel->jurisdiction === Country::Canada && $featuresPayroll)
                                <div class="space-y-4 rounded-lg border border-border p-4" data-test="company-quebec-payroll-card">
                                    <div>
                                        <flux:heading size="sm">{{ __('Quebec payroll') }}</flux:heading>
                                        <flux:subheading>{{ __('Employer levies for Quebec employees, remitted to Revenu Québec. Leave at 0 if you have none.') }}</flux:subheading>
                                    </div>

                                    <div class="grid grid-cols-1 gap-4 md:grid-cols-2">
                                        <flux:input
                                            type="number"
                                            step="0.01"
                                            wire:model="qhsfRatePct"
                                            :label="__('QHSF rate (%)')"
                                            :description="__('Health Services Fund, on Quebec gross pay.')"
                                            data-test="company-qhsf-rate-input"
                                        />
                                        <flux:input
                                            type="number"
                                            step="0.01"
                                            wire:model="cnesstRatePct"
                                            :label="__('CNESST rate (%)')"
                                            :description="__('Occupational health & safety, on Quebec insurable earnings.')"
                                            data-test="company-cnesst-rate-input"
                                        />
                                    </div>

                                    <flux:switch
                                        wire:model="wsdrfApplicable"
                                        :label="__('Subject to the 1% workforce skills development levy (WSDRF)')"
                                        :description="__('Reconciled on the RL-1 Summary: 1% of Quebec payroll less recorded eligible training.')"
                                        data-test="company-wsdrf-applicable-input"
                                    />
                                </div>
                            @endif

                            <div class="space-y-4 rounded-lg border border-border p-4" data-test="company-organization-type-card">
                                <div>
                                    <flux:heading size="sm">{{ __('Organization type') }}</flux:heading>
                                    <flux:subheading>{{ __('How your organization is legally structured. Determines which CRA returns apply and how equity is presented.') }}</flux:subheading>
                                </div>

                                @if ($companyModel->organization_type === null)
                                    <flux:select
                                        wire:model="organizationType"
                                        :label="__('Organization type')"
                                        :description="__('This can be set only once — it cannot be changed after saving.')"
                                        data-test="company-organization-type-select"
                                    >
                                        <flux:select.option value="">{{ __('Not set') }}</flux:select.option>
                                        @foreach (OrganizationType::options($companyModel->jurisdiction) as $option)
                                            <flux:select.option value="{{ $option['value'] }}">{{ $option['label'] }} — {{ $option['description'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                @else
                                    <div data-test="company-organization-type-display">
                                        <flux:text class="font-medium">{{ $companyModel->organization_type->label($companyModel->jurisdiction) }}</flux:text>
                                        <flux:text class="mt-1 text-sm text-muted-foreground">{{ __('The organization type is set once and cannot be changed.') }}</flux:text>
                                    </div>
                                @endif
                            </div>

                            @if ($companyModel->organization_type?->isNonProfit())
                                <div class="space-y-4 rounded-lg border border-border p-4" data-test="company-nonprofit-card">
                                    <div>
                                        <flux:heading size="sm">{{ __('Non-profit & charity') }}</flux:heading>
                                        <flux:subheading>{{ __('Your legal tier and how you account for restricted contributions.') }}</flux:subheading>
                                    </div>

                                    <flux:select wire:model.live="legalStructure" :label="__('Legal structure')" :description="$companyModel->jurisdiction === Country::Canada && $companyModel->organization_type !== OrganizationType::Charity ? __('Only Registered charity, with its CRA number, turns on the T3010 and official donation receipts.') : null" data-test="company-legal-structure-select">
                                        <flux:select.option value="">{{ __('Not specified') }}</flux:select.option>
                                        @foreach (LegalStructure::options() as $option)
                                            <flux:select.option value="{{ $option['value'] }}">{{ $option['label'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>

                                    @if ($companyModel->isSetUpAsCharity() || LegalStructure::tryFrom($legalStructure)?->requiresCharityRegistration())
                                        <flux:input
                                            wire:model="charityRegistrationNumber"
                                            :label="__('CRA charity registration number')"
                                            placeholder="123456789RR0001"
                                            :description="__('Your Business Number with RR program account. Required to issue official donation receipts and file the T3010.')"
                                            data-test="company-charity-number-input"
                                        />
                                    @endif

                                    <flux:select wire:model.live="contributionMethod" :label="__('Contribution accounting method')" data-test="company-contribution-method-select">
                                        <flux:select.option value="">{{ __('Not specified') }}</flux:select.option>
                                        @foreach (ContributionMethod::options() as $option)
                                            <flux:select.option value="{{ $option['value'] }}">{{ $option['label'] }}</flux:select.option>
                                        @endforeach
                                    </flux:select>

                                    @if ($contributionMethod === ContributionMethod::RestrictedFund->value)
                                        <flux:switch
                                            wire:model="featuresFunds"
                                            :label="__('Fund accounting')"
                                            :description="__('Tag transaction lines with a fund and report per fund. Enabling seeds a default General Fund.')"
                                            data-test="company-features-funds-input"
                                        />
                                    @endif

                                    <p class="text-sm text-muted-foreground">{{ __('Changing the contribution method only affects how new restricted contributions are recorded and how statements present — it never reclassifies existing entries.') }}</p>
                                </div>
                            @endif

                            <div class="space-y-4 rounded-lg border border-border p-4">
                                <div>
                                    <flux:heading size="sm">{{ __('Sidebar branding') }}</flux:heading>
                                    <flux:subheading>{{ __('Controls the icon and label shown above the organization switcher.') }}</flux:subheading>
                                </div>

                                @php
                                    $previewLogo = $logo
                                        ? $logo->temporaryUrl()
                                        : (! $removeLogo ? $companyModel->logoUrl() : null);
                                    $previewInitials = $brandInitials !== ''
                                        ? mb_strtoupper($brandInitials)
                                        : $companyModel->brandInitials();
                                    $previewName = $brandName !== '' ? $brandName : $companyName;
                                @endphp

                                <div class="flex items-center gap-3 rounded-md bg-muted p-3">
                                    <div
                                        class="flex aspect-square size-10 items-center justify-center overflow-hidden rounded-md"
                                        style="background-color: {{ $brandBackgroundColor ?: '#18181b' }}; color: {{ $brandTextColor ?: '#ffffff' }};"
                                    >
                                        @if ($previewLogo)
                                            <img src="{{ $previewLogo }}" alt="{{ $previewName }}" class="size-full object-cover" />
                                        @else
                                            <span class="text-sm font-semibold leading-none">{{ $previewInitials }}</span>
                                        @endif
                                    </div>
                                    <div class="text-sm font-semibold">{{ $previewName }}</div>
                                </div>

                                <flux:input wire:model.live.debounce.400ms="brandName" :label="__('Display name')" :description="__('Shown in the sidebar. Leave blank to use the organization name.')" data-test="company-brand-name-input" />

                                <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
                                    <flux:input wire:model.live.debounce.400ms="brandInitials" :label="__('Initials')" maxlength="4" data-test="company-brand-initials-input" />
                                    <flux:field>
                                        <flux:label>{{ __('Text color') }}</flux:label>
                                        <input type="color" wire:model.live="brandTextColor" class="h-10 w-full cursor-pointer rounded-md border border-border bg-card" data-test="company-brand-text-color-input" />
                                    </flux:field>
                                    <flux:field>
                                        <flux:label>{{ __('Background color') }}</flux:label>
                                        <input type="color" wire:model.live="brandBackgroundColor" class="h-10 w-full cursor-pointer rounded-md border border-border bg-card" data-test="company-brand-bg-color-input" />
                                    </flux:field>
                                </div>

                                <flux:input type="file" wire:model="logo" accept="image/*" :label="__('Logo')" :description="__('PNG, JPG, or SVG up to 2 MB. Replaces the initials when set.')" data-test="company-logo-input" />

                                @if ($companyModel->logo_path && ! $logo)
                                    <flux:checkbox wire:model.live="removeLogo" :label="__('Remove current logo on save')" data-test="company-logo-remove" />
                                @endif
                            </div>

                            <div class="space-y-4 rounded-lg border border-border p-4">
                                <div>
                                    <flux:heading size="sm">{{ __('Document logo') }}</flux:heading>
                                    <flux:subheading>{{ __('The logo printed on invoices, estimates and other PDF documents, in place of the organization name. Falls back to the sidebar logo if left blank.') }}</flux:subheading>
                                </div>

                                @php
                                    $documentLogoPreview = $documentLogo
                                        ? $documentLogo->temporaryUrl()
                                        : (! $removeDocumentLogo && $companyModel->document_logo_path
                                            ? Storage::disk(StorageDisks::logos())->url($companyModel->document_logo_path)
                                            : null);
                                @endphp

                                @if ($documentLogoPreview)
                                    <div class="flex items-center rounded-md bg-muted p-3">
                                        <img src="{{ $documentLogoPreview }}" alt="{{ $companyName }}" style="max-height: {{ $documentLogoMaxHeight }}px;" class="w-auto object-contain" />
                                    </div>
                                @endif

                                <flux:input type="file" wire:model="documentLogo" accept="image/*" :label="__('Logo image')" :description="__('PNG, JPG, or SVG up to 2 MB.')" data-test="company-document-logo-input" />

                                <flux:input type="number" wire:model="documentLogoMaxHeight" :label="__('Logo height on documents (px)')" min="24" max="160" :description="__('Recommended 48–80px. Controls how large the logo prints on documents.')" data-test="company-document-logo-height-input" />

                                @if ($companyModel->document_logo_path && ! $documentLogo)
                                    <flux:checkbox wire:model.live="removeDocumentLogo" :label="__('Remove current document logo on save')" data-test="company-document-logo-remove" />
                                @endif
                            </div>

                            <flux:button variant="primary" type="submit" data-test="company-save-button">
                                {{ __('Save') }}
                            </flux:button>
                        </form>
                    </div>
                @else
                    <div>
                        <flux:heading>{{ $companyData['name'] }}</flux:heading>
                    </div>
                @endif
            </div>

            @if (auth()->user()->permissions($companyModel)->allows(Activity::ClosingDate, PermissionAction::Modify))
                <div class="space-y-6">
                    <div>
                        <flux:heading>{{ __('Close the books') }}</flux:heading>
                        <flux:subheading>{{ __('Lock the books through a date to stop new, edited, or voided transactions on or before it. Requires your account password.') }}</flux:subheading>
                    </div>

                    <flux:card class="flex flex-wrap items-center justify-between gap-4">
                        @if ($companyModel->lock_date)
                            <div class="flex items-center gap-2">
                                <flux:icon.lock-closed variant="solid" class="text-amber-600" />
                                <div>
                                    <flux:text class="font-medium">{{ __('Books locked through :date', ['date' => $companyModel->lock_date->toDateString()]) }}</flux:text>
                                    <flux:text size="sm" class="text-muted-foreground" data-test="lock-mode-summary">
                                        {{ $companyModel->lockMode() === PeriodLockMode::Warn
                                            ? __('Changes on or before this date need a confirmation.')
                                            : __('Changes on or before this date are blocked; anyone allowed to change a closed period can override with their password.') }}
                                    </flux:text>
                                </div>
                            </div>
                        @else
                            <flux:text class="text-muted-foreground">{{ __('The books are open. No closing date is set.') }}</flux:text>
                        @endif

                        <flux:modal.trigger name="lock-period">
                            <flux:button variant="primary" size="sm" icon="lock-closed" data-test="lock-period-button">
                                {{ $companyModel->lock_date ? __('Change lock date') : __('Close the books') }}
                            </flux:button>
                        </flux:modal.trigger>
                    </flux:card>
                </div>
            @endif

            @if ($this->permissions->canUpdateCompany)
                @php
                    $stripeLocked = ! app(\App\Support\Security\SensitiveFeatureGate::class)->allows(\App\Enums\SensitiveFeature::StripeConnect, $companyModel, auth()->user());
                @endphp
                <div class="space-y-6">
                    <div>
                        <flux:heading>{{ __('Online payments') }}</flux:heading>
                        <flux:subheading>{{ __('Connect Stripe so customers can pay invoices by card in the payment portal.') }}</flux:subheading>
                    </div>

                    <flux:card class="flex flex-wrap items-center justify-between gap-4">
                        @if ($companyModel->stripeConnectionNeedsAttention())
                            <div class="flex items-center gap-2">
                                <flux:icon.exclamation-triangle variant="solid" class="text-amber-500" />
                                <div>
                                    <flux:text class="font-medium">{{ __('Stripe connection needs attention') }}</flux:text>
                                    <flux:text size="sm" class="text-muted-foreground">{{ __('Card payments are paused until you reconnect your Stripe account.') }}</flux:text>
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                @unless ($stripeLocked)
                                    <flux:button
                                        :href="route('settings.stripe.connect', ['company' => $companyModel->slug])"
                                        variant="primary"
                                        size="sm"
                                        icon="credit-card"
                                        data-test="stripe-reconnect"
                                    >
                                        {{ __('Reconnect Stripe') }}
                                    </flux:button>
                                @endunless
                                <form method="POST" action="{{ route('settings.stripe.disconnect', ['company' => $companyModel->slug]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <flux:button type="submit" variant="ghost" size="sm" data-test="stripe-disconnect">{{ __('Disconnect') }}</flux:button>
                                </form>
                            </div>
                        @elseif ($companyModel->hasStripeConnected())
                            <div class="flex items-center gap-2">
                                <flux:icon.check-badge variant="solid" class="text-green-600" />
                                <div>
                                    <flux:text class="font-medium">{{ __('Stripe connected') }}</flux:text>
                                    <flux:text size="sm" class="text-muted-foreground">{{ $companyModel->stripe_account_id }}</flux:text>
                                </div>
                            </div>
                            <form method="POST" action="{{ route('settings.stripe.disconnect', ['company' => $companyModel->slug]) }}">
                                @csrf
                                @method('DELETE')
                                <flux:button type="submit" variant="ghost" size="sm" data-test="stripe-disconnect">{{ __('Disconnect') }}</flux:button>
                            </form>
                        @else
                            <flux:text class="text-muted-foreground">{{ __('Not connected.') }}</flux:text>
                            @unless ($stripeLocked)
                                <flux:button
                                    :href="route('settings.stripe.connect', ['company' => $companyModel->slug])"
                                    variant="primary"
                                    size="sm"
                                    icon="credit-card"
                                    data-test="stripe-connect"
                                >
                                    {{ __('Connect Stripe') }}
                                </flux:button>
                            @endunless
                        @endif
                    </flux:card>
                    <x-two-factor-required :feature="\App\Enums\SensitiveFeature::StripeConnect" :company="$companyModel" />
                </div>
            @endif

            <div class="space-y-3" data-test="users-summary">
                <flux:heading>{{ __('Users and roles') }}</flux:heading>
                <flux:card class="flex flex-wrap items-center justify-between gap-4">
                    <flux:text>
                        {{ __('Users: :count', ['count' => $memberCount]) }}
                        @if ($invitationCount > 0)
                            · {{ __('Pending invitations: :count', ['count' => $invitationCount]) }}
                        @endif
                    </flux:text>
                    <flux:button icon="users" :href="route('settings.users-and-roles', ['company' => $companyModel->slug])" wire:navigate data-test="manage-users-and-roles">{{ __('Manage users and roles') }}</flux:button>
                </flux:card>
            </div>

            @if ($this->permissions->canDeleteCompany && ! $companyData['is_personal'])
                <div class="space-y-6">
                    <div>
                        <flux:heading>{{ __('Delete organization') }}</flux:heading>
                        <flux:subheading>{{ __('Permanently delete your organization') }}</flux:subheading>
                    </div>

                    <div class="space-y-4 rounded-lg border border-red-200 bg-red-50 p-4 text-red-700 dark:border-red-200/10 dark:bg-red-900/20 dark:text-red-100">
                        <div>
                            <p class="font-medium">{{ __('Warning') }}</p>
                            <p class="text-sm">{{ __('Please proceed with caution, this cannot be undone.') }}</p>
                        </div>

                        <flux:modal.trigger name="delete-company">
                            <flux:button variant="danger" data-test="delete-company-button">
                                {{ __('Delete organization') }}
                            </flux:button>
                        </flux:modal.trigger>
                    </div>
                </div>
            @endif
        </div>
    </x-pages::settings.layout>

    @if (auth()->user()->permissions($companyModel)->allows(Activity::ClosingDate, PermissionAction::Modify))
        <flux:modal name="lock-period" focusable class="max-w-md">
            <form wire:submit="confirmLockDate" class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Close the books') }}</flux:heading>
                    <flux:subheading>{{ __('Choose what happens when someone posts, edits, or voids a transaction dated on or before the lock date.') }}</flux:subheading>
                </div>

                <div class="space-y-4">
                    <flux:input
                        type="date"
                        wire:model="lockDate"
                        :label="__('Lock date')"
                        :description="__('Leave blank to remove the lock and reopen the books.')"
                        data-test="lock-period-date"
                    />

                    <flux:radio.group wire:model="lockMode" :label="__('When someone changes the closed period')" data-test="lock-period-mode">
                        @foreach (PeriodLockMode::cases() as $mode)
                            <flux:radio
                                value="{{ $mode->value }}"
                                :label="$mode->label()"
                                :description="$mode->description()"
                                data-test="lock-period-mode-{{ $mode->value }}"
                            />
                        @endforeach
                    </flux:radio.group>

                    <x-identity-confirmation model="lockPassword" :label="__('Your account password')" test-id="lock-period-password" />
                </div>

                <div class="flex justify-end space-x-2 rtl:space-x-reverse">
                    <flux:modal.close>
                        <flux:button variant="filled">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="primary" type="submit" data-test="lock-period-submit">{{ __('Confirm') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    @endif

    @if ($this->permissions->canDeleteCompany && ! $companyData['is_personal'])
        <livewire:pages::companies.delete-company-modal :company="$companyModel" />
    @endif
</section>
