<?php

use App\Actions\Banking\SaveCheque;
use App\Actions\Documents\MatchInboxItemToStatementLine;
use App\Actions\Payroll\SavePayRun;
use App\Enums\AccountSubtype;
use App\Enums\BillStatus;
use App\Enums\ChequeStatus;
use App\Enums\CompanyRole;
use App\Enums\Country;
use App\Enums\GiftType;
use App\Enums\InboxItemSource;
use App\Enums\InboxItemStatus;
use App\Enums\InvoiceStatus;
use App\Enums\MembershipStatus;
use App\Enums\PayBasis;
use App\Enums\StatementLineMatchStatus;
use App\Enums\TaxReturnStatus;
use App\Models\Account;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmployeePayrollProfile;
use App\Models\InboxItem;
use App\Models\JournalEntry;
use App\Models\OpeningBalanceState;
use App\Models\PayrollSchedule;
use App\Models\TaxCode;
use App\Models\TaxReturn;
use App\Models\Transfer;
use App\Models\User;
use App\Notifications\NewDeviceLoginNotification;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\PayRunPoster;
use App\Services\Reconciliation\BankReconciliationService;
use App\Services\Reporting\FinancialRatios;
use App\Services\Tax\TaxReturnFiler;
use App\Support\Currency;
use App\Support\Locales;
use App\Support\Reporting\ComparisonPeriod;
use App\Support\Reporting\RenderableReports;
use App\Support\Reporting\ReportDatePresets;
use App\Support\Search\StatusBadge;
use App\Support\Translation\RecordCopy;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Livewire\Livewire;

/*
 * Messages a French-speaking user reads: refusals raised in the services,
 * confirmations, statuses, labels built from lists, and validation errors.
 */

beforeEach(function () {
    $this->user = User::factory()->create(['locale' => 'fr', 'email_verified_at' => now()]);
    $this->company = Company::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
    app()->instance('current_company', $this->company);
    Locales::apply('fr');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    Locales::apply('en');
});

/** The message a refusal carries, or '' when nothing was refused. */
function frenchMessagesRefusal(Closure $attempt): string
{
    try {
        $attempt();
    } catch (Throwable $e) {
        return $e->getMessage();
    }

    return '';
}

function frenchMessagesAccount(AccountSubtype $subtype): Account
{
    return Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
}

it('confirms a voided cheque in French', function () {
    $cheque = app(SaveCheque::class)->handle([
        'bank_account_id' => frenchMessagesAccount(AccountSubtype::Bank)->id,
        'cheque_no' => '501',
        'cheque_date' => '2026-03-01',
        'payee_name' => 'Fournisseur',
        'lines' => [['account_id' => frenchMessagesAccount(AccountSubtype::Expense)->id, 'description' => 'Frais', 'amount_cents' => 2500]],
    ]);
    app(ChequePoster::class)->post($cheque->fresh());

    Livewire::test('pages::cheques.show', ['company' => $this->company, 'cheque' => $cheque->fresh()])
        ->call('void')
        ->assertDispatched('toast-show', fn (string $name, array $params): bool => data_get($params, 'slots.text') === 'Chèque annulé.');
});

it('names cheques in French whichever spelling the country uses', function (Country $country) {
    expect($country->cheque())->toBe('Chèque')
        ->and($country->cheque('plural'))->toBe('Chèques')
        ->and($country->chequeLabel('print'))->toBe('Imprimer le chèque');
})->with([Country::Canada, Country::UnitedStates, Country::UnitedKingdom]);

it('explains a second reconciliation in progress in French', function () {
    $service = app(BankReconciliationService::class);
    $bank = frenchMessagesAccount(AccountSubtype::Bank);
    $service->begin($bank, CarbonImmutable::parse('2026-03-31'), 0);

    expect(frenchMessagesRefusal(fn () => $service->begin($bank, CarbonImmutable::parse('2026-04-30'), 0)))
        ->toContain('rapprochement')
        ->not->toContain('reconciliation');
});

it('explains a bank transaction that is already recorded in French', function () {
    $bank = frenchMessagesAccount(AccountSubtype::Bank);
    $import = BankStatementImport::factory()->create(['account_id' => $bank->id]);
    $entry = JournalEntry::create(['entry_no' => 'JE-FR-1', 'entry_date' => '2026-01-01']);
    $line = BankStatementLine::factory()->create([
        'bank_statement_import_id' => $import->id,
        'account_id' => $bank->id,
        'amount_cents' => -5000,
        'match_status' => StatementLineMatchStatus::Created->value,
        'created_journal_entry_id' => $entry->id,
    ]);
    $item = InboxItem::create(['source' => InboxItemSource::Upload, 'status' => InboxItemStatus::NeedsReview, 'original_filename' => 'r.pdf', 'mime' => 'application/pdf']);

    expect(frenchMessagesRefusal(fn () => app(MatchInboxItemToStatementLine::class)->handle($item, $line, [])))
        ->toBe('Cette opération bancaire a déjà été enregistrée.');
});

it('explains a statement that is already imported in French', function () {
    $import = BankStatementImport::factory()->committed()->create(['account_id' => frenchMessagesAccount(AccountSubtype::Bank)->id]);

    expect(frenchMessagesRefusal(fn () => app(StatementImportCommitter::class)->commit($import)))
        ->not->toBe('')
        ->not->toBe('This statement has already been committed.');
});

it('says in French why an overlapping tax return cannot be filed', function () {
    $agency = TaxCode::query()->where('code', 'GST')->firstOrFail()->agency_id;

    $filed = TaxReturn::create([
        'tax_agency_id' => $agency, 'tax_return_no' => 'TR-1',
        'period_start' => '2026-01-01', 'period_end' => '2026-03-31', 'status' => TaxReturnStatus::Draft,
    ]);
    app(TaxReturnFiler::class)->file($filed);

    $overlap = TaxReturn::create([
        'tax_agency_id' => $agency, 'tax_return_no' => 'TR-2',
        'period_start' => '2026-03-01', 'period_end' => '2026-05-31', 'status' => TaxReturnStatus::Draft,
    ]);

    Livewire::test('pages::tax-returns.show', ['company' => $this->company, 'tax_return' => $overlap])
        ->call('file')
        ->assertDispatched('toast-show', function (string $name, array $params): bool {
            $text = (string) data_get($params, 'slots.text');

            return $text !== '' && $text === __('A filed tax return already covers part of this period for this agency.')
                && $text !== 'A filed tax return already covers part of this period for this agency.';
        });
});

it('says in French that a pay run must be calculated before it is posted', function () {
    $this->company->update(['address_country' => 'CA', 'features_payroll' => true]);
    $schedule = PayrollSchedule::factory()->create();
    $employee = Contact::create(['display_name' => 'Aline Roy', 'is_employee' => true]);
    EmployeePayrollProfile::factory()->create([
        'contact_id' => $employee->id, 'province_of_employment' => 'ON', 'pay_basis' => PayBasis::Salary->value,
        'annual_salary_cents' => 5200000, 'payroll_schedule_id' => $schedule->id,
    ]);
    $run = app(SavePayRun::class)->handle([
        'payroll_schedule_id' => $schedule->id, 'period_start_date' => '2026-03-01', 'period_end_date' => '2026-03-14',
        'pay_date' => '2026-03-20', 'bank_account_id' => Account::query()->where('code', '1000')->value('id'),
        'lines' => [['contact_id' => $employee->id]],
    ]);

    expect(frenchMessagesRefusal(fn () => app(PayRunPoster::class)->post($run->fresh())))
        ->toContain('cycle de paie')
        ->not->toContain('calculated pay run');
});

it('has French for every report period, comparison and package report', function () {
    $catalog = json_decode((string) file_get_contents(lang_path('fr.json')), true, flags: JSON_THROW_ON_ERROR);

    $labels = [
        ...array_values(ReportDatePresets::options()),
        ...array_values(ComparisonPeriod::options()),
        ...array_column(RenderableReports::all(), 'label'),
    ];

    expect(array_values(array_diff(array_unique($labels), array_keys($catalog))))->toBe([]);
});

it('shows the report controls and the management package form in French', function () {
    $this->get(route('reports.income-statement', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('Période précédente')
        ->assertDontSee('This Fiscal Year-to-date')
        ->assertDontSee('Prior period');

    $this->get(route('reports.management', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('Balance de vérification')
        ->assertDontSee('Trial Balance');
});

it('counts days and months in French on the insights page', function () {
    $ratios = app(FinancialRatios::class)->compute(
        ['revenue_cents' => 100000, 'ar_cents' => 50000, 'days' => 30, 'cash_cents' => 300000, 'operating_expense_cents' => 10000, 'ap_cents' => 1000],
        [['net_cents' => -100000]],
    );

    expect($ratios['dso_days']['display'])->toBe('15 jours')
        ->and($ratios['cash_runway_months']['display'])->toBe('3 mois');
});

it('reads Void as a status in French, agreeing with the document', function () {
    expect(InvoiceStatus::Void->label())->toBe('Annulée')
        ->and(BillStatus::Void->label())->toBe('Annulée')
        ->and(ChequeStatus::Void->label())->toBe('Annulé')
        ->and(StatusBadge::for(InvoiceStatus::Void)[0])->toBe('Annulée')
        ->and(StatusBadge::for(InvoiceStatus::Partial)[0])->not->toBe('partial');

    $this->get(route('invoices.index', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSeeHtmlInOrder(['value="void"', 'Annulée']);

    Locales::apply('en');

    expect(InvoiceStatus::Void->label())->toBe('Void')
        ->and(ChequeStatus::Void->label())->toBe('Void');
});

it('puts the minus sign before the currency symbol on the dashboard', function () {
    $page = Livewire::test('pages::dashboard.index', ['company' => $this->company])->instance();

    expect($page->formatWhole(-552500))->toBe('-$5,525')
        ->and($page->formatWhole(24891000))->toBe('$248,910')
        ->and($page->formatWhole(-20))->toBe('$0');
});

it('translates the document of a sales tax line when it is shown', function () {
    expect(RecordCopy::taxDocument('Invoice INV-12'))->toBe('Facture INV-12')
        ->and(RecordCopy::taxDocument('Void of Credit memo CM-3'))->toBe('Annulation — Note de crédit CM-3')
        ->and(RecordCopy::taxDocument('Tax return TR-4 adjustments'))->toContain('TR-4')->not->toContain('adjustments')
        ->and(RecordCopy::taxDocument('Invoices of old'))->toBe('Invoices of old');

    Locales::apply('en');

    expect(RecordCopy::taxDocument('Void of Credit memo CM-3'))->toBe('Void of Credit memo CM-3')
        ->and(RecordCopy::taxDocument('Tax return TR-4 adjustments'))->toBe('Tax return TR-4 adjustments');
});

it('names seeded records, weekdays and places in French on the pages that list them', function () {
    $bank = frenchMessagesAccount(AccountSubtype::Bank);
    $transfer = Transfer::create([
        'transfer_no' => 'XFR-1', 'transfer_date' => '2026-03-01', 'amount_cents' => 1000,
        'from_account_id' => $bank->id, 'to_account_id' => frenchMessagesAccount(AccountSubtype::UndepositedFunds)->id,
    ]);

    $this->get(route('transfers.show', ['company' => $this->company->slug, 'transfer' => $transfer->id]))
        ->assertOk()
        ->assertSee('Fonds non déposés')
        ->assertDontSee('Undeposited Funds');

    $this->get(route('bills.create', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('Payable à la réception')
        ->assertDontSee('Due on receipt');

    $this->get(route('deadlines.index', ['company' => $this->company->slug]))
        ->assertOk()
        ->assertSee('lun.');

    expect(Locales::name('British Columbia'))->toBe('Colombie-Britannique')
        ->and(Currency::name('GBP'))->toBe('Livre sterling');
});

it('keeps the region names in English for the files sent to the CRA', function () {
    expect(Country::Canada->regions()['BC'])->toBe('British Columbia');
});

it('gives validation errors in French, with the field named in French', function () {
    $errors = Validator::make(
        ['f_email' => 'nope', 'lines' => [['account_id' => null]]],
        ['f_email' => ['email'], 'lines.*.account_id' => ['required'], 'due_date' => ['required']],
    )->errors();

    expect($errors->first('f_email'))->toBe('Le champ courriel doit être une adresse courriel valide.')
        ->and($errors->first('lines.0.account_id'))->toBe('Le champ compte est obligatoire.')
        ->and($errors->first('due_date'))->toBe('Le champ date d’échéance est obligatoire.');
});

it('covers every validation, sign-in and password message the framework has', function () {
    $keys = fn (string $file): array => array_keys(Arr::dot(
        array_diff_key(require $file, ['custom' => 1, 'attributes' => 1]),
    ));

    foreach (['auth', 'pagination', 'passwords', 'validation'] as $group) {
        $english = $keys(base_path("vendor/laravel/framework/src/Illuminate/Translation/lang/en/{$group}.php"));

        expect(array_values(array_diff($english, $keys(lang_path("fr/{$group}.php")))))->toBe([], "lang/fr/{$group}.php");
    }
});

it('writes the new sign-in email in French', function () {
    $mail = (new NewDeviceLoginNotification('203.0.113.5', null, CarbonImmutable::parse('2026-03-04 15:00')))->toMail($this->user);

    expect($mail->subject)->toBe('Nouvelle connexion à votre compte LineLedger')
        ->and(implode(' ', $mail->introLines))->toContain('Appareil : Appareil inconnu')->toContain('mars 2026')
        ->and($mail->actionText)->toBe('Vérifier les paramètres de sécurité');
});

it('tells the membership statuses apart and agrees them with "adhésion"', function () {
    $labels = fn (): array => array_map(fn (MembershipStatus $status): string => $status->label(), MembershipStatus::cases());

    expect($labels())->toBe(['Active', 'Échue', 'Expirée', 'Annulée'])
        ->and(Locales::using('en', $labels))->toBe(['Active', 'Lapsed', 'Expired', 'Cancelled']);

    // The help page names the badges as they read.
    $this->get(route('docs.members'))->assertOk()
        ->assertSee('Active — ')->assertSee('Échue — ')->assertSee('Expirée — ');
});

it('calls a gift of money a gift, not the cash account', function () {
    expect(GiftType::Cash->label())->toBe('Don en argent')
        ->and(GiftType::InKind->label())->toBe('Don en nature')
        ->and(Locales::using('en', fn (): string => GiftType::Cash->label()))->toBe('Cash')
        ->and(__('Cash'))->toBe('Caisse');
});

it('says in French what an import will do with each row', function () {
    $registered = Locales::using('en', RecordCopy::importActions(...));

    foreach (glob(app_path('Services/{Migration,OpeningBalances}/Importers/*.php'), GLOB_BRACE) as $file) {
        // Each 'action' => … or $action = … up to the end of its expression.
        preg_match_all('/(?:\'action\' =>|\$action =)[^;\]]+?(?:,\n|;|\])/', file_get_contents($file), $actions);
        preg_match_all("/ '([^']+)'(?! =>)/", implode("\n", $actions[0]), $words);

        expect(array_values(array_diff($words[1], $registered)))->toBe([], basename($file));
    }

    OpeningBalanceState::create(['company_id' => $this->company->id, 'as_of_date' => '2026-06-30']);
    $code = frenchMessagesAccount(AccountSubtype::Bank)->code;

    Livewire::test('pages::opening-balances.trial-balance', ['company' => $this->company])
        ->set('importFile', UploadedFile::fake()->createWithContent('tb.csv', "account_code,debit,credit\n{$code},100.00,\n"))
        ->call('previewImport')
        ->assertHasNoErrors()
        ->assertSeeHtml('<td class="px-3 py-1.5">créer</td>');
});
