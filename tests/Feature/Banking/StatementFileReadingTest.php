<?php

use App\Enums\AccountSubtype;
use App\Enums\BankStatementFormat;
use App\Enums\BankStatementImportStatus;
use App\Enums\Country;
use App\Enums\StatementRowProblem;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankImportProfile;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Banking\Import\StatementImportProcessor;
use App\Services\Banking\Import\StatementMetadataExtractor;
use App\Services\Reconciliation\BankReconciliationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/*
 * From a statement file to its statement lines, one fixture per thing banks do
 * differently (tests/fixtures/bank-statements, invented data). A value that
 * can't be read is reported on its row: never zero, never another date, never
 * dropped without a word. No file here may reach the AI service.
 */

beforeEach(function () {
    Storage::fake('local');
    Http::preventStrayRequests();
    Http::fake();
});

afterEach(function () {
    Http::assertNothingSent();
    app()->forgetInstance('current_company');
});

function statementReadingCompany(Country $country = Country::Canada): Company
{
    $company = Company::factory()->forCountry($country)->create();
    app()->instance('current_company', $company);
    actAsCompanyOwner($company);

    return $company;
}

function statementReadingAccount(AccountSubtype $subtype = AccountSubtype::Bank): Account
{
    return Account::query()->where('subtype', $subtype->value)->orderBy('code')->firstOrFail();
}

function statementReadingFixture(string $name): string
{
    return (string) file_get_contents(base_path('tests/fixtures/bank-statements/'.$name));
}

/** Import a file's content into the account, as the upload does, and process it. */
function statementReadingImport(Account $account, string $name, ?string $content = null): BankStatementImport
{
    $content ??= statementReadingFixture($name);
    $extension = pathinfo($name, PATHINFO_EXTENSION);

    $import = BankStatementImport::create([
        'account_id' => $account->id,
        'source_format' => BankStatementFormat::fromExtension($extension)->value,
        'original_filename' => $name,
        'status' => BankStatementImportStatus::Uploaded->value,
    ]);

    $path = 'attachments/'.$account->company_id.'/bank_statement_imports/'.$import->id.'/'.Str::ulid().'.'.$extension;
    Storage::disk('local')->put($path, $content);

    $import->update(['attachment_id' => Attachment::create([
        'attachable_type' => $import->getMorphClass(),
        'attachable_id' => $import->id,
        'disk' => 'local',
        'path' => $path,
        'original_filename' => $name,
        'mime_type' => 'application/octet-stream',
        'size_bytes' => strlen($content),
    ])->id]);

    app(StatementImportProcessor::class)->process($import->fresh());

    return $import->fresh();
}

/** Upload through the wizard, the way a person does. */
function statementReadingUpload(Account $account, string $name, ?string $content = null): mixed
{
    return Livewire::test('pages::banking.import', ['company' => $account->company])
        ->set('account_id', $account->id)
        ->set('upload', UploadedFile::fake()->createWithContent($name, $content ?? statementReadingFixture($name)))
        ->call('startImport');
}

function statementReadingLatest(): BankStatementImport
{
    return BankStatementImport::query()->latest('id')->firstOrFail();
}

/** @return array<string, array{0: string, 1: int}> description => [date, cents], in file order */
function statementReadingLines(BankStatementImport $import): array
{
    return $import->lines()->orderBy('id')->get()
        ->mapWithKeys(fn ($line) => [$line->description => [$line->txn_date->toDateString(), (int) $line->amount_cents]])
        ->all();
}

/** @return list<array{0: ?int, 1: string}> [row, problem] */
function statementReadingProblems(BankStatementImport $import): array
{
    return array_map(fn (array $row) => [$row['row'], $row['problem']], $import->parse_meta['unread_rows']);
}

function statementReadingPdf(string $text): string
{
    return Pdf::loadHTML('<html><body><pre style="font-size: 9px">'.e($text).'</pre></body></html>')->output();
}

// ---- Dates ----

it('reads a day-first file on the right dates, from any row that shows the order', function (Country $country) {
    statementReadingCompany($country);

    // The first twelve rows could be either; only the last two can't be month first.
    $import = statementReadingImport(statementReadingAccount(), 'uk-day-first.csv');
    $lines = statementReadingLines($import);

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and($lines['CARD PAYMENT 5'])->toBe(['2026-03-05', -105])
        ->and($lines['SALARY'])->toBe(['2026-03-15', 250000])
        ->and($lines['RENT'])->toBe(['2026-03-28', -90000])
        ->and($import->statement_begin_date->toDateString())->toBe('2026-03-01')
        ->and($import->statement_end_date->toDateString())->toBe('2026-03-28')
        ->and($import->parse_meta['unread_rows'])->toBe([]);
})->with([Country::UnitedKingdom, Country::Canada]);

it('asks about dates that could be read both ways, starting from the country’s order', function (Country $country, string $format, string $expected) {
    $company = statementReadingCompany($country);

    $component = statementReadingUpload(statementReadingAccount(), 'uk-day-first-unclear.csv');

    expect(statementReadingLatest()->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and(statementReadingLatest()->lines()->count())->toBe(0);

    $component->assertSee('Are these dates day first or month first?')
        ->assertSee('Day first: 3/2/2026 is February 3, 2026')
        ->assertSee('Month first: 3/2/2026 is March 2, 2026')
        ->assertSet('mapping.dateFormat', $format)
        ->assertSet('mapping.amountColumn', 'Amount')
        ->assertSet('saveProfile', true)
        ->call('applyMapping')
        ->assertHasNoErrors();

    expect(statementReadingLatest()->status)->toBe(BankStatementImportStatus::Ready)
        ->and(statementReadingLines(statementReadingLatest())['OFFICE RENT'])->toBe([$expected, -65000]);

    $this->get(route('banking.import', ['company' => $company->slug]))->assertOk();
})->with([
    'United Kingdom' => [Country::UnitedKingdom, 'd/m/Y', '2026-02-03'],
    'Canada' => [Country::Canada, 'm/d/Y', '2026-03-02'],
]);

it('reads the dates the way the person chose, and asks only once per layout', function () {
    statementReadingCompany(Country::UnitedStates);
    $account = statementReadingAccount();

    statementReadingUpload($account, 'uk-day-first-unclear.csv')
        ->set('mapping.dateFormat', 'd/m/Y')
        ->call('applyMapping');

    expect(statementReadingLines(statementReadingLatest())['TRAIN FARE'])->toBe(['2026-02-12', -4820]);

    statementReadingLatest()->delete();
    $next = statementReadingImport($account, 'next.csv', "Date,Description,Amount,Balance\n4/3/2026,OFFICE RENT,-650.00,700.00\n");

    expect($next->status)->toBe(BankStatementImportStatus::Ready)
        ->and(statementReadingLines($next)['OFFICE RENT'])->toBe(['2026-03-04', -65000]);
});

it('asks again about a day and month order saved before anyone was asked', function () {
    statementReadingCompany(Country::UnitedKingdom);
    $account = statementReadingAccount();
    $headers = ['Date', 'Description', 'Amount', 'Balance'];

    // As saved by the older card question, which didn't show that the order was a guess.
    $profile = BankImportProfile::factory()->create([
        'account_id' => $account->id,
        'header_signature' => sha1(strtolower(implode('|', $headers))),
        'mapping' => ['amountMode' => 'single', 'dateColumn' => 'Date', 'descriptionColumns' => ['Description'], 'amountColumn' => 'Amount', 'balanceColumn' => 'Balance', 'dateFormat' => 'm/d/Y', 'decimalSeparator' => '.', 'flipSign' => false],
    ]);

    statementReadingUpload($account, 'uk-day-first-unclear.csv')
        ->assertSee('Are these dates day first or month first?')
        ->assertSet('mapping.dateFormat', 'd/m/Y')
        ->call('applyMapping');

    expect(statementReadingLines(statementReadingLatest())['OFFICE RENT'])->toBe(['2026-02-03', -65000])
        ->and(BankImportProfile::query()->count())->toBe(1)
        ->and($profile->fresh()->mapping['dateFormat'])->toBe('d/m/Y');

    // Answered: the next such file imports straight away.
    expect(statementReadingImport($account, 'next.csv', "Date,Description,Amount,Balance\n4/3/2026,OFFICE RENT,-1.00,1.00\n")->status)
        ->toBe(BankStatementImportStatus::Ready);
});

it('asks again when a saved profile’s date format leaves rows unread', function () {
    statementReadingCompany(Country::UnitedKingdom);
    $account = statementReadingAccount();

    BankImportProfile::factory()->create([
        'account_id' => $account->id,
        'header_signature' => sha1('date|description|amount'),
        'mapping' => ['amountMode' => 'single', 'dateColumn' => 'Date', 'descriptionColumns' => ['Description'], 'amountColumn' => 'Amount', 'dateFormat' => 'm/d/Y', 'decimalSeparator' => '.', 'flipSign' => false, 'dateFormatConfirmed' => true],
    ]);

    statementReadingUpload($account, 'uk-day-first.csv')
        ->assertSee('2 rows of the file could not be read')
        ->assertSee('SALARY')
        ->assertSet('mapping.dateFormat', 'd/m/Y')
        ->call('applyMapping');

    expect(statementReadingLines(statementReadingLatest())['SALARY'])->toBe(['2026-03-15', 250000]);
});

it('never turns an impossible date into another one', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'dates.csv', "Date,Description,Amount\n01/13/2026,COFFEE,-4.50\n02/30/2026,BOOKS,-20.00\n13/13/2026,FUEL,-40.00\n");

    expect(statementReadingLines($import))->toBe(['COFFEE' => ['2026-01-13', -450]])
        ->and(statementReadingProblems($import))->toBe([[3, 'date'], [4, 'date']])
        ->and($import->parse_meta['unread_rows'][0])->toMatchArray(['date' => '02/30/2026', 'description' => 'BOOKS', 'amount' => '-20.00']);
});

it('reads a date however the bank writes it', function (string $written) {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount\n\"{$written}\",COFFEE,-4.50\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(statementReadingLines($import))->toBe(['COFFEE' => ['2026-01-15', -450]]);
})->with([
    '2026-Jan-15', '2026 Jan 15', 'Jan-15-26', 'Jan 15/26', 'Jan 15, 26', '15/Jan/26', '15/Jan/2026',
    '20260115120000', '20260115120000.000[-5:EST]', '202601151200', '2026-01-15Z', '2026-01-15-05:00',
]);

it('asks for the last day of the statement when the dates have no year', function (string $first, string $last) {
    $this->travelTo('2026-02-03');
    statementReadingCompany();
    $csv = "Date,Description,Amount\n{$first},GROCERY STORE,-45.00\n{$last},PARKING,-4.50\n";

    $component = statementReadingUpload(statementReadingAccount(), 'bank.csv', $csv);

    expect(statementReadingLatest()->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and(statementReadingLatest()->parse_meta['unread_rows'] ?? [])->toBe([]);

    $component->assertSee('Last day of the statement')
        ->assertSet('mapping.closingDate', '2026-01-05')
        ->set('mapping.closingDate', '')
        ->call('applyMapping')
        ->assertHasErrors('mapping.closingDate')
        ->set('mapping.closingDate', '2026-01-14')
        ->call('applyMapping')
        ->assertHasNoErrors();

    expect(array_map(fn (array $line) => $line[0], statementReadingLines(statementReadingLatest())))->toBe(['GROCERY STORE' => '2025-12-28', 'PARKING' => '2026-01-05'])
        // The mapping is remembered, its year isn't: the next file asks again.
        ->and(BankImportProfile::query()->sole()->mapping)->not->toHaveKey('closingDate');

    statementReadingLatest()->delete();

    expect(statementReadingImport(statementReadingAccount(), 'next.csv', $csv)->status)->toBe(BankStatementImportStatus::NeedsMapping);
})->with([
    'day first' => ['28 Dec', '5 Jan'],
    'month first' => ['Dec 28', 'Jan. 5'],
    'with a dash' => ['28-Dec', '05-Jan'],
]);

it('takes the year from another date in the file', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Posted,Description,Amount\nDec 28,2025-12-29,GROCERY STORE,-45.00\nJan 05,2026-01-06,PARKING,-4.50\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[0], statementReadingLines($import)))->toBe(['GROCERY STORE' => '2025-12-28', 'PARKING' => '2026-01-05']);
});

it('says so when a PDF has no year anywhere', function () {
    $this->travelTo('2026-02-03');
    statementReadingCompany();

    $component = statementReadingUpload(statementReadingAccount(), 'statement.pdf', statementReadingPdf("Dec 28   GROCERY STORE   -45.00\nFeb 01   PARKING   -4.50\nFeb 02   BOOKS   -20.00\n"));

    expect(array_map(fn (array $line) => $line[0], statementReadingLines(statementReadingLatest())))
        ->toBe(['GROCERY STORE' => '2025-12-28', 'PARKING' => '2026-02-01', 'BOOKS' => '2026-02-02']);
    $component->assertSee('The dates in this PDF have no year. We read them as December 28, 2025 to February 2, 2026.');
});

// ---- Encodings ----

it('reads accented payees from a Windows-1252, UTF-8 with a byte-order mark or UTF-16 file', function (string $file, int $count) {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), $file);

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and($import->lines()->count())->toBe($count)
        ->and(statementReadingLines($import)['Café Dépanneur'])->toBe(['2026-01-03', -450])
        ->and(statementReadingLines($import)['PAYROLL'])->toBe(['2026-01-05', 200000]);
})->with([
    ['windows-1252.csv', 3],
    ['utf8-bom.csv', 2],
    ['utf16.csv', 2],
]);

it('keeps the punctuation Windows-1252 adds to Latin-1', function () {
    statementReadingCompany();

    expect(statementReadingLines(statementReadingImport(statementReadingAccount(), 'windows-1252.csv')))
        ->toHaveKey('Hôtel L’Étoile – séjour');
});

it('reports a file it can’t open instead of crashing', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'broken.xlsx', 'not an Excel file');

    expect($import->status)->toBe(BankStatementImportStatus::Failed)
        ->and($import->error_message)->toContain('could not be opened');
});

// ---- Signs ----

it('reads DR and CR markers with or without a space, on amounts and balances', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'dr-cr-suffixes.csv');

    expect(statementReadingLines($import))->toBe([
        'POS PURCHASE GROCERY' => ['2026-03-02', -4500],
        'CHEQUE 104' => ['2026-03-03', -10500],
        'PAYROLL DEPOSIT' => ['2026-03-05', 100000],
        'BANK FEE' => ['2026-03-06', -500],
    ])
        ->and($import->lines()->orderBy('id')->pluck('balance_cents')->map(fn ($c) => (int) $c)->all())->toBe([5500, -5000, 95000, 94500])
        ->and($import->statement_end_balance_cents)->toBe(94500);
});

it('reads a PDF with DR and CR markers and an overdrawn balance', function (string $extractor) {
    config()->set('banking.statement_import.pdf.extractor', $extractor);
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'statement.pdf', statementReadingPdf(statementReadingFixture('dr-cr-statement.txt')));

    expect($import->error_message)->toBeNull()
        ->and(statementReadingLines($import))->toBe([
            'POS PURCHASE GROCERY' => ['2026-03-02', -4500],
            'CHEQUE 104' => ['2026-03-03', -10500],
            'PAYROLL DEPOSIT' => ['2026-03-05', 100000],
        ])
        ->and($import->statement_end_balance_cents)->toBe(95000)
        ->and($import->parse_meta['unread_rows'])->toBe([]);
})->with(['auto', 'smalot']);

it('keeps card charges as charges when the balance is the amount owed', function (string $file, string $chargesPositive, array $expected, int $closing) {
    statementReadingCompany();
    $card = statementReadingAccount(AccountSubtype::CreditCard);

    $component = statementReadingUpload($card, $file)
        ->assertSee('How does this file show card charges?')
        ->assertSet('mapping.flipSign', $chargesPositive)
        ->call('applyMapping');

    $import = statementReadingLatest();

    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe($expected)
        // What is owed is a negative balance in the books, where the reconciliation starts.
        ->and($import->statement_end_balance_cents)->toBe($closing);

    $component->assertOk();
})->with([
    'charges negative' => ['visa-balance-owed.csv', '0', ['GROCERY STORE' => -4500, 'GAS STATION' => -3000, 'PAYMENT THANK YOU' => 17500, 'BOOKSHOP' => -2000], -2000],
    'charges positive, newest first, mostly refunds' => ['visa-balance-owed-newest-first.csv', '1', ['REFUND HARDWARE STORE' => 1200, 'REFUND BOOKSHOP' => 4000, 'PAYMENT THANK YOU' => 10000, 'HARDWARE STORE' => -8000], -4800],
]);

it('reads a card file that only marks its credits', function () {
    statementReadingCompany();

    statementReadingUpload(statementReadingAccount(AccountSubtype::CreditCard), 'visa.csv', "Date,Description,Amount,Balance\n2026-03-02,GROCERY STORE,45.00,145.00\n2026-03-03,GAS STATION,30.00,175.00\n2026-03-13,PAYMENT,180.00CR,5.00CR\n")
        ->assertSet('mapping.flipSign', '1')
        ->call('applyMapping');

    expect(array_map(fn (array $line) => $line[1], statementReadingLines(statementReadingLatest())))
        ->toBe(['GROCERY STORE' => -4500, 'GAS STATION' => -3000, 'PAYMENT' => 18000])
        ->and(statementReadingLatest()->statement_end_balance_cents)->toBe(500);
});

it('opens a card reconciliation at the balance owed, so it can balance', function () {
    statementReadingCompany();
    $card = statementReadingAccount(AccountSubtype::CreditCard);
    $expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->firstOrFail();

    // A new card: everything on it is in this file.
    statementReadingUpload($card, 'visa.csv', "Date,Description,Amount,Balance\n2026-03-02,GROCERY STORE,45.00,45.00\n2026-03-13,GAS STATION,30.00,75.00\n")
        ->call('applyMapping');

    $import = statementReadingLatest();
    $import->lines()->update(['match_status' => 'created', 'suggested_account_id' => $expense->id]);

    $rec = app(StatementImportCommitter::class)->commit($import->fresh());

    expect($rec)->toBeInstanceOf(BankReconciliation::class)
        ->and($rec->ending_balance_cents)->toBe(-7500)
        ->and(app(BankReconciliationService::class)->differenceCents($rec))->toBe(0);
});

it('reads a card PDF’s plain amounts as charges and its credits as payments', function () {
    statementReadingCompany();
    $card = statementReadingAccount(AccountSubtype::CreditCard);

    $withBalance = statementReadingPdf(<<<'TXT'
        Statement period March 1, 2026 to March 31, 2026
        Mar 01   Previous balance                          100.00
        Mar 02   GROCERY STORE               45.00         145.00
        Mar 10   PAYMENT THANK YOU           150.00CR      5.00CR
        TXT);
    $amountsOnly = statementReadingPdf(<<<'TXT'
        Statement period April 1, 2026 to April 30, 2026
        Apr 02   GROCERY STORE               45.00
        Apr 10   PAYMENT THANK YOU          -145.00
        New balance                          20.00
        TXT);

    $first = statementReadingImport($card, 'march.pdf', $withBalance);
    $second = statementReadingImport($card, 'april.pdf', $amountsOnly);

    expect(statementReadingLines($first))->toBe(['GROCERY STORE' => ['2026-03-02', -4500], 'PAYMENT THANK YOU' => ['2026-03-10', 15000]])
        ->and($first->statement_end_balance_cents)->toBe(500)
        ->and(statementReadingLines($second))->toBe(['GROCERY STORE' => ['2026-04-02', -4500], 'PAYMENT THANK YOU' => ['2026-04-10', 14500]])
        ->and($second->statement_end_balance_cents)->toBe(-2000);
});

it('does not flip a newest-first bank file that has two equal amounts in a row', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Balance\n2026-01-20,PARKING B,-4.50,91.00\n2026-01-19,PARKING A,-4.50,95.50\n2026-01-15,CAFE,-10.00,100.00\n");

    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))
        ->toBe(['PARKING B' => -450, 'PARKING A' => -450, 'CAFE' => -1000]);
});

it('takes the closing balance from the top of a newest-first file', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Balance\n2026-01-20,FEE,-5.00,90.50\n2026-01-20,PARKING,-4.50,95.50\n2026-01-15,CAFE,-10.00,100.00\n");

    expect($import->statement_end_balance_cents)->toBe(9050);
});

// ---- Number formats ----

it('reads European separators, also when every amount is over a thousand', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'european-separators.csv');

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(statementReadingLines($import))->toBe([
            'LOYER' => ['2026-01-14', -125000],
            'CLIENT DUPONT' => ['2026-01-15', 340050],
            'SALAIRES' => ['2026-01-20', -210075],
        ])
        ->and($import->statement_end_balance_cents)->toBe(1004975);
});

it('asks which mark is the decimal one when the amounts don’t show it', function () {
    statementReadingCompany();

    statementReadingUpload(statementReadingAccount(), 'thousands.csv', "Date;Description;Amount\n2026-01-14;LOYER;-1.250\n2026-01-15;CLIENT;3.400\n")
        ->assertSee('could be 1,250 or 1.25')
        ->set('mapping.decimalSeparator', ',')
        ->call('applyMapping');

    expect(statementReadingLines(statementReadingLatest()))->toBe(['LOYER' => ['2026-01-14', -125000], 'CLIENT' => ['2026-01-15', 340000]]);
});

it('reads a PDF with decimal commas', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'releve.pdf', statementReadingPdf(<<<'TXT'
        Statement period 2026-01-01 to 2026-01-31
        2026-01-14   LOYER                  -1.250,00
        2026-01-15   CLIENT DUPONT           3.400,50
        TXT));

    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['LOYER' => -125000, 'CLIENT DUPONT' => 340050]);
});

it('reads OFX 1.x with decimal commas and accents, and OFX 2.x', function () {
    statementReadingCompany();

    $first = statementReadingImport(statementReadingAccount(), 'ofx1-decimal-comma.ofx');
    $second = statementReadingImport(statementReadingAccount(), 'ofx2.ofx');

    expect(statementReadingLines($first))->toBe([
        'Café Dépanneur' => ['2026-01-05', -4500],
        'DEPOT CLIENT' => ['2026-01-06', 125050],
        'FRAIS' => ['2026-01-07', -750],
    ])
        ->and($first->statement_end_balance_cents)->toBe(219800)
        ->and($first->lines()->orderBy('id')->pluck('external_id')->all())->toBe(['A-1', 'A-2', 'A-3'])
        ->and(statementReadingLines($second))->toBe([
            'Boulangerie Léa' => ['2026-02-03', -104510],
            'CLIENT TRANSFER' => ['2026-02-04', 150000],
        ])
        ->and($second->statement_end_balance_cents)->toBe(45490)
        // 31 February and "N/A" are reported by the transaction's place in the file.
        ->and(statementReadingProblems($second))->toBe([[3, 'date'], [4, 'amount']]);
});

it('reads an Excel file’s own dates and numbers', function () {
    statementReadingCompany();

    $path = (string) tempnam(sys_get_temp_dir(), 'statement-reading');
    $writer = new XlsxWriter;
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Date', 'Description', 'Amount', 'Balance']));
    $dated = [(new Style)->withFormat('dd/mm/yyyy')];
    $writer->addRow(Row::fromValuesWithStyles([new DateTimeImmutable('2026-02-03'), 'OFFICE RENT', -1250.5, 749.5], $dated));
    $writer->addRow(Row::fromValuesWithStyles([new DateTimeImmutable('2026-02-04'), 'PARKING', -4.25, 745.25], $dated));
    $writer->close();

    $import = statementReadingImport(statementReadingAccount(), 'statement.xlsx', (string) file_get_contents($path));
    @unlink($path);

    expect(statementReadingLines($import))->toBe(['OFFICE RENT' => ['2026-02-03', -125050], 'PARKING' => ['2026-02-04', -425]]);
});

// ---- Rows that can't be read ----

it('reports each row it can’t read, by its number in the file, and imports the rest', function () {
    statementReadingCompany();

    $component = statementReadingUpload(statementReadingAccount(), 'unreadable-rows.csv');
    $import = statementReadingLatest();

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(statementReadingLines($import))->toBe(['COFFEE SHOP' => ['2026-01-13', -450], 'HYDRO' => ['2026-01-18', -12000]])
        ->and($import->parse_meta['unread_count'])->toBe(4)
        ->and(statementReadingProblems($import))->toBe([[5, 'date'], [6, 'amount'], [7, 'columns'], [8, 'missing_date']])
        // The opening balance and the total aren't transactions.
        ->and($import->parse_meta['rows_skipped'])->toBe(2);

    $component->assertSee('4 rows of the file could not be read')
        ->assertSee('TOTAL WINE')
        ->assertSee(StatementRowProblem::Date->label())
        ->assertSee(StatementRowProblem::Columns->label());
});

it('lists the lines on the review screen in the file’s order', function () {
    statementReadingCompany();

    statementReadingUpload(statementReadingAccount(), 'bank.csv', "Date,Description,Amount\n2026-01-13,FIRST SHOP,-4.50\n2026-01-14,SECOND SHOP,-12.00\n2026-01-15,THIRD SHOP,-20.00\n");

    // MySQL finds an import's lines through the index on their fingerprint, SQLite
    // through the one on their suggested contact: both give them the other way round.
    $contacts = Contact::factory()->count(3)->create()->pluck('id')->sortDesc()->values();

    foreach (['FIRST SHOP' => 'c', 'SECOND SHOP' => 'b', 'THIRD SHOP' => 'a'] as $description => $letter) {
        statementReadingLatest()->lines()->where('description', $description)->update([
            'fingerprint' => str_repeat($letter, 40),
            'suggested_contact_id' => $contacts->shift(),
        ]);
    }

    Livewire::test('pages::banking.import', ['company' => app('current_company')])
        ->set('account_id', statementReadingAccount()->id)
        ->assertSeeInOrder(['FIRST SHOP', 'SECOND SHOP', 'THIRD SHOP']);
});

it('refuses half of a debit and credit pair it can’t read', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'columns.csv', "Date,Description,Withdrawals,Deposits\n2026-01-13,COFFEE,4.50,-\n2026-01-14,PAYROLL,0.00,\"2,000.00\"\n2026-01-15,TRANSFER,1x0.00,20.00\n2026-01-16,NOTE ONLY,,\n");

    expect(statementReadingLines($import))->toBe(['COFFEE' => ['2026-01-13', -450], 'PAYROLL' => ['2026-01-14', 200000]])
        ->and(statementReadingProblems($import))->toBe([[4, 'amount'], [5, 'missing_amount']]);
});

it('reads one Debit/Credit column as a signed amount', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Debit/Credit\n2026-01-13,COFFEE,-4.50\n2026-01-14,PAYROLL,2000.00\n");

    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['COFFEE' => -450, 'PAYROLL' => 200000]);
});

it('takes the sign from a column that says debit or credit', function () {
    statementReadingCompany(Country::UnitedStates);

    $import = statementReadingImport(statementReadingAccount(), 'capital-one-360.csv');

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe([
            'Withdrawal to HILLTOP RENTALS' => -40000,
            'Debit Card Purchase - CORNER GAS' => -6000,
            'Deposit from NORTH STUDIO' => 50000,
            'Debit Card Purchase - BLUE CAFE' => -500,
            'Deposit from HARBOUR DESIGN' => 100000,
        ])
        ->and($import->statement_end_balance_cents)->toBe(103500)
        ->and($import->parse_meta['unread_rows'])->toBe([]);
});

it('knows the ways banks write debit and credit', function (string $heading, string $out, string $in, string $amount = 'Amount') {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,{$amount},{$heading}\n2026-01-13,STORE,45.00,{$out}\n2026-01-14,CLIENT,1000.00,{$in}\n2026-01-15,RENT,650.00,{$out}\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['STORE' => -4500, 'CLIENT' => 100000, 'RENT' => -65000]);
})->with([
    ['Debit/Credit', 'Debit', 'Credit'],
    ['Credit Debit Indicator', 'DBIT', 'CRDT'],
    ['Transaction Type', 'DEBIT', 'CREDIT'],
    ['DR/CR', 'DR', 'CR'],
    ['D/C', 'D', 'C'],
    ['Débit/Crédit', 'Débit', 'Crédit', 'Montant'],
    ['Type', 'débit', 'crédit', 'Montant'],
]);

it('reads a month of withdrawals only, when the column says they are debits', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Debit/Credit\n2026-01-13,STORE,45.00,Debit\n2026-01-15,RENT,650.00,Debit\n");

    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['STORE' => -4500, 'RENT' => -65000]);
});

it('keeps the sign of amounts that have one, whatever the type column says', function () {
    statementReadingCompany();

    // "Debit" is the card it was paid with, refunds included.
    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Type,Balance\n2026-01-13,STORE,-45.00,Debit,955.00\n2026-01-14,STORE REFUND,20.00,Debit,975.00\n2026-01-15,CLIENT,1000.00,Credit,1975.00\n2026-01-16,FEE,-5.00,Fee,1970.00\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['STORE' => -4500, 'STORE REFUND' => 2000, 'CLIENT' => 100000, 'FEE' => -500]);
});

it('reads a reversed debit as money back when the balance shows it', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Debit/Credit,Balance\n2026-01-13,STORE,45.00,Debit,955.00\n2026-01-14,STORE REVERSAL,-45.00,Debit,1000.00\n2026-01-15,CLIENT,200.00,Credit,1200.00\n2026-01-16,RENT,650.00,Debit,550.00\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['STORE' => -4500, 'STORE REVERSAL' => 4500, 'CLIENT' => 20000, 'RENT' => -65000]);
});

it('reports a row that says neither debit nor credit', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Transaction Type\n2026-01-13,STORE,45.00,Debit\n2026-01-14,CLIENT,1000.00,Credit\n2026-01-15,ADJUSTMENT,12.00,Other\n");

    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['STORE' => -4500, 'CLIENT' => 100000])
        ->and(statementReadingProblems($import))->toBe([[4, 'direction']])
        ->and(StatementRowProblem::Direction->label())->toBe('The row doesn’t say whether it is money in or money out.');
});

it('takes a card file at its word when it says debit or credit', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(AccountSubtype::CreditCard), 'visa.csv', "Date,Description,Type of Transaction,Amount\n2026-01-15,STORE,Debit,45.00\n2026-01-10,PAYMENT,Credit,-100.00\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['STORE' => -4500, 'PAYMENT' => 10000]);
});

it('asks about the sign when the balance goes up for some amounts and down for others', function () {
    statementReadingCompany();

    // No sign anywhere, and no column that says which way the money went.
    $component = statementReadingUpload(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Way,Balance\n2026-01-05,ACME PAY,1000.00,from,1000.00\n2026-01-15,STORE,5.00,to,995.00\n2026-01-16,DEPOSIT,500.00,from,1495.00\n2026-01-18,RENT,400.00,to,1095.00\n");

    expect(statementReadingLatest()->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and(statementReadingLatest()->lines()->count())->toBe(0);

    $component->assertSee('Which amounts are money in?')
        ->assertSee('Debit or credit column (optional)')
        // A checkbox shows "0" as ticked, so it has to be a boolean.
        ->assertSetStrict('mapping.flipSign', false);
});

it('asks when an amount has a minus in one debit row and none in another', function () {
    statementReadingCompany();
    $csv = "Date,Description,Amount,Debit/Credit\n2026-01-13,STORE,45.00,Debit\n2026-01-14,BOOKS,20.00,Debit\n2026-01-15,STORE REVERSAL,-45.00,Debit\n2026-01-16,CLIENT,200.00,Credit\n";

    statementReadingUpload(statementReadingAccount(), 'bank.csv', $csv)
        ->assertSee('Which amounts are money in?')
        ->assertSet('mapping.directionColumn', 'Debit/Credit')
        ->call('applyMapping');

    expect(array_map(fn (array $line) => $line[1], statementReadingLines(statementReadingLatest())))
        ->toBe(['STORE' => -4500, 'BOOKS' => -2000, 'STORE REVERSAL' => 4500, 'CLIENT' => 20000])
        ->and(BankImportProfile::query()->sole()->mapping['directionColumn'])->toBe('Debit/Credit');
});

it('stops at the mapping step when the only amount column holds no amounts', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Debit/Credit,Sum\n2026-01-13,STORE,Debit,45.00\n2026-01-14,CLIENT,Credit,1000.00\n");

    expect($import->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and($import->lines()->count())->toBe(0);
});

it('lets the person name the debit or credit column of a file it doesn’t know', function () {
    statementReadingCompany();

    statementReadingUpload(statementReadingAccount(), 'bank.csv', "Jour,Nom,Somme,Sens\n2026-01-13,MAGASIN,45.00,Débit\n2026-01-14,CLIENT,1000.00,Crédit\n")
        ->set('mapping.amountColumn', 'Somme')
        ->set('mapping.directionColumn', 'Sens')
        ->call('applyMapping');

    expect(array_map(fn (array $line) => $line[1], statementReadingLines(statementReadingLatest())))->toBe(['MAGASIN' => -4500, 'CLIENT' => 100000]);
});

it('points out a debit or credit column the person left out, once', function () {
    statementReadingCompany();

    $component = statementReadingUpload(statementReadingAccount(), 'bank.csv', "Jour,Nom,Somme,Sens\n2026-01-13,MAGASIN,45.00,Débit\n2026-01-14,CLIENT,1000.00,Crédit\n")
        ->set('mapping.amountColumn', 'Somme')
        ->call('applyMapping')
        ->assertSee('Which amounts are money in?')
        ->assertSet('mapping.directionColumn', 'Sens');

    expect(statementReadingLatest()->lines()->count())->toBe(0);

    // Their answer stands, whatever it is.
    $component->set('mapping.directionColumn', '')->call('applyMapping');

    expect(array_map(fn (array $line) => $line[1], statementReadingLines(statementReadingLatest())))->toBe(['MAGASIN' => 4500, 'CLIENT' => 100000]);
});

it('asks again about a mapping saved before debit and credit columns were read', function () {
    statementReadingCompany();
    $card = statementReadingAccount(AccountSubtype::CreditCard);

    $profile = BankImportProfile::factory()->create([
        'account_id' => $card->id,
        'header_signature' => sha1('date|description|amount|type'),
        'mapping' => ['amountMode' => 'single', 'dateColumn' => 'Date', 'descriptionColumns' => ['Description'], 'amountColumn' => 'Amount', 'dateFormat' => 'Y-m-d', 'decimalSeparator' => '.', 'flipSign' => true],
    ]);
    $csv = "Date,Description,Amount,Type\n2026-01-15,STORE,45.00,Debit\n2026-01-18,PAYMENT,100.00,Credit\n";

    statementReadingUpload($card, 'visa.csv', $csv)
        ->assertSee('Which amounts are money in?')
        ->assertSet('mapping.directionColumn', 'Type')
        ->call('applyMapping');

    expect(array_map(fn (array $line) => $line[1], statementReadingLines(statementReadingLatest())))->toBe(['STORE' => -4500, 'PAYMENT' => 10000])
        ->and($profile->fresh()->mapping['directionColumn'])->toBe('Type');
});

it('does not turn a newest-first file round on the word of one out-of-order day', function () {
    statementReadingCompany();

    // Newest day first, but oldest first within the 20th.
    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount,Balance\n2026-01-20,PARKING A,-4.50,95.50\n2026-01-20,PARKING B,-4.50,91.00\n2026-01-15,CAFE,-10.00,100.00\n");

    expect($import->mapping['flipSign'] ?? false)->toBeFalse()
        ->and($import->status)->toBe(BankStatementImportStatus::NeedsMapping);
});

// ---- Files without headings, and balance rows ----

it('keeps the first transaction of a file without headings', function () {
    statementReadingCompany();

    $component = statementReadingUpload(statementReadingAccount(), 'td-no-headings.csv');
    $import = statementReadingLatest();

    expect($import->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and($import->parse_meta['headers'])->toBe(['column_1', 'column_2', 'column_3', 'column_4', 'column_5'])
        ->and($import->parse_meta['sample_rows'][0]['column_2'])->toBe('BLUE CAFE');

    // The columns are named by what is in them.
    $component->assertSee('Column 1 (01/13/2026)')
        ->assertSee('Column 4 (2000.00)')
        ->set('mapping.amountMode', 'debit_credit')
        ->set('mapping.debitColumn', 'column_3')
        ->set('mapping.creditColumn', 'column_4')
        ->set('mapping.balanceColumn', 'column_5')
        ->set('mapping.dateFormat', 'm/d/Y')
        ->set('saveProfile', true)
        ->set('profileName', 'TD')
        ->call('applyMapping')
        ->assertHasNoErrors();

    expect(statementReadingLines(statementReadingLatest()))->toBe([
        'BLUE CAFE' => ['2026-01-13', -450],
        'CORNER GROCERY' => ['2026-01-14', -1200],
        'HARBOUR DESIGN PAY' => ['2026-01-15', 200000],
        'HILLTOP RENTALS' => ['2026-01-20', -115000],
    ])
        ->and(statementReadingLatest()->statement_end_balance_cents)->toBe(183350);

    // Next month's file has the same columns, so the saved mapping reads it.
    statementReadingLatest()->delete();
    $next = statementReadingImport(statementReadingAccount(), 'next.csv', "02/13/2026,BOOKS,20.00,,1813.50\n");

    expect($next->status)->toBe(BankStatementImportStatus::Ready)
        ->and(statementReadingLines($next))->toBe(['BOOKS' => ['2026-02-13', -2000]]);
});

it('numbers the rows of a file without headings from its first line', function () {
    statementReadingCompany();

    statementReadingUpload(statementReadingAccount(), 'bank.csv', "2026-01-13;LOYER;-1.250,00\n2026-02-30;CLIENT;45,50\n2026-01-15;CAFÉ;-4,50\n")
        ->set('mapping.amountColumn', 'column_3')
        ->set('mapping.decimalSeparator', ',')
        ->call('applyMapping');

    expect(array_map(fn (array $line) => $line[1], statementReadingLines(statementReadingLatest())))->toBe(['LOYER' => -125000, 'CAFÉ' => -450])
        ->and(statementReadingProblems(statementReadingLatest()))->toBe([[2, 'date']]);
});

it('leaves out dated balance rows that have an amount', function (string $opening, string $closing) {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Amount\n2026-01-01,\"{$opening}\",1000.00\n2026-01-05,COFFEE,-4.50\n2026-01-06,BALANCE TRANSFER,-50.00\n2026-01-07,NEW BALANCE VANCOUVER,-120.00\n2026-01-08,Opening balance transfer from savings,25.00\n2026-01-31,\"{$closing}\",850.50\n");

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and(array_map(fn (array $line) => $line[1], statementReadingLines($import)))
        ->toBe(['COFFEE' => -450, 'BALANCE TRANSFER' => -5000, 'NEW BALANCE VANCOUVER' => -12000, 'Opening balance transfer from savings' => 2500])
        ->and($import->parse_meta['rows_skipped'])->toBe(2)
        ->and($import->parse_meta['unread_rows'])->toBe([]);
})->with([
    ['Opening balance', 'Closing balance'],
    ['OPENING BALANCE:', 'CLOSING BALANCE 31/01/2026'],
    ['Beginning balance as of 01/01/2026', 'Ending balance as of January 31, 2026'],
    ['Balance brought forward', 'Balance carried forward'],
    ['Solde d’ouverture', 'Solde de clôture'],
    ['SOLDE PRÉCÉDENT', 'Solde au 31 janvier 2026'],
    ['Solde reporté', 'Solde final'],
]);

it('reports a dated row named like a total when no running balance shows it is a transaction', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'bank.csv', "Date,Description,Debit,Credit,Balance\n2026-01-05,COFFEE,4.50,,995.50\n2026-01-06,TOTAL,30.00,,965.50\n2026-01-31,Closing Balance,,965.50,965.50\n2026-01-31,Total,34.50,0.00,\n");

    // The first is a filling station.
    expect(array_map(fn (array $line) => $line[1], statementReadingLines($import)))->toBe(['COFFEE' => -450, 'TOTAL' => -3000])
        ->and(statementReadingProblems($import))->toBe([[5, 'maybe_total']])
        ->and($import->statement_end_balance_cents)->toBe(96550)
        ->and($import->statement_end_date->toDateString())->toBe('2026-01-06');
});

it('goes back to the mapping step when no row can be read, with a format that fits', function () {
    statementReadingCompany();

    // Headings the detector doesn't know, so the person maps the columns by hand.
    $component = statementReadingUpload(statementReadingAccount(), 'releve.csv', "Jour;Libellé;Montant\n14.01.2026;LOYER;-1.250,00\n15.01.2026;CLIENT;45,50\n");

    $component->assertSet('mapping.dateFormat', 'Y-m-d')
        ->set('mapping.amountColumn', 'Montant')
        ->set('saveProfile', true)
        ->set('profileName', 'Relevé')
        ->call('applyMapping')
        ->assertSee('2 rows of the file could not be read')
        ->assertSet('mapping.dateFormat', 'd.m.Y')
        ->assertSee('31.01.2026 (d.m.Y)');

    expect(statementReadingLatest()->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and(BankImportProfile::query()->count())->toBe(0);

    $component->set('mapping.decimalSeparator', ',')->call('applyMapping');

    expect(statementReadingLines(statementReadingLatest()))->toBe(['LOYER' => ['2026-01-14', -125000], 'CLIENT' => ['2026-01-15', 4550]])
        ->and(BankImportProfile::query()->count())->toBe(1);
});

it('reports a PDF row it can’t read and keeps the next one right', function () {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'statement.pdf', statementReadingPdf(<<<'TXT'
        Statement period February 1, 2026 to February 28, 2026
        Feb 01   Opening balance                           100.00
        Feb 30   CHEQUE 104                  10.00          90.00
        Feb 12   TOTAL FITNESS CLUB          20.00          70.00
        Feb 13   GROCERY STORE                5.00          35.00
        Feb 14   PAYROLL DEPOSIT            100.00         135.00
        Feb 28   Closing totals             135.00         100.00
        TXT));

    expect(statementReadingLines($import))->toBe([
        'TOTAL FITNESS CLUB' => ['2026-02-12', -2000],
        'PAYROLL DEPOSIT' => ['2026-02-14', 10000],
    ])
        ->and(array_column($import->parse_meta['unread_rows'], 'problem'))->toBe(['date', 'balance'])
        ->and($import->parse_meta['unread_rows'][1]['description'])->toContain('GROCERY STORE');
});

it('reads a PDF that prints the balance once a day', function (string $file, array $expected, int $closing, string $extractor) {
    config()->set('banking.statement_import.pdf.extractor', $extractor);
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'statement.pdf', statementReadingPdf(statementReadingFixture($file)));

    expect($import->error_message)->toBeNull()
        ->and(statementReadingLines($import))->toBe($expected)
        ->and($import->statement_end_balance_cents)->toBe($closing)
        ->and($import->parse_meta['unread_rows'])->toBe([]);
})->with([
    'TD' => ['td-daily-balance.txt', [
        'BLUE CAFE' => ['2026-01-05', -450],
        'CORNER GROCERY' => ['2026-01-05', -1200],
        'HARBOUR DESIGN PAY' => ['2026-01-15', 200000],
        'HILLTOP RENTALS' => ['2026-01-20', -115000],
        'E-TRANSFER NORTH STUDIO' => ['2026-01-20', 45000],
        'MONTHLY ACCOUNT FEE' => ['2026-01-20', -1695],
    ], 226655],
    'RBC, with the date once a day too' => ['rbc-date-once-a-day.txt', [
        'Contactless purchase - 4411 BLUE CAFE' => ['2026-01-05', -450],
        'Online transfer - 8020' => ['2026-01-05', -1200],
        'Payroll HARBOUR DESIGN' => ['2026-01-15', 200000],
        'Misc payment HILLTOP RENTALS' => ['2026-01-20', -115000],
        'e-Transfer NORTH STUDIO' => ['2026-01-20', 45000],
    ], 228350],
    'Scotiabank' => ['scotiabank.txt', [
        'Point of sale purchase' => ['2026-01-05', -450],
        'Deposit NORTH STUDIO' => ['2026-01-05', 2000],
        'Service charge' => ['2026-01-06', -200],
        'Cheque 104' => ['2026-01-12', -65000],
    ], 36350],
])->with(['auto', 'smalot']);

it('reads all of a PDF’s dates in one order, and says so when it had to assume it', function () {
    statementReadingCompany(Country::UnitedKingdom);

    $component = statementReadingUpload(statementReadingAccount(), 'statement.pdf', statementReadingPdf("03/02/2026  OFFICE RENT   -650.00\n05/02/2026  CLIENT TRANSFER  1,200.00\n"));

    expect(statementReadingLines(statementReadingLatest()))->toBe(['OFFICE RENT' => ['2026-02-03', -65000], 'CLIENT TRANSFER' => ['2026-02-05', 120000]]);
    $component->assertSee('We read them day first');

    statementReadingLatest()->delete();
    $clear = statementReadingImport(statementReadingAccount(), 'statement.pdf', statementReadingPdf("05/03/2026  OFFICE RENT   -650.00\n15/03/2026  CLIENT TRANSFER  1,200.00\n"));

    expect(statementReadingLines($clear)['OFFICE RENT'][0])->toBe('2026-03-05')
        ->and($clear->parse_meta['date_order_assumed'])->toBeNull();
});

it('puts the December rows of a statement that closes in January in the year before', function (string $period) {
    statementReadingCompany();

    $import = statementReadingImport(statementReadingAccount(), 'statement.pdf', statementReadingPdf($period."\nDec 28   GROCERY STORE   -45.00\nJan 05   PARKING   -4.50\n"));

    expect(array_map(fn (array $line) => $line[0], statementReadingLines($import)))->toBe(['GROCERY STORE' => '2025-12-28', 'PARKING' => '2026-01-05']);
})->with([
    'Statement period December 15, 2025 to January 14, 2026',
    'For the period ending January 14, 2026',
]);

it('fills the reconcile form from a card statement with what is owed as a negative balance', function () {
    statementReadingCompany();
    $card = statementReadingAccount(AccountSubtype::CreditCard);

    $path = tempnam(sys_get_temp_dir(), 'statement-reading');
    file_put_contents($path, statementReadingPdf("Statement period April 1, 2026 to April 30, 2026\nApr 02   GROCERY STORE   45.00\nNew balance   45.00\n"));

    $meta = app(StatementMetadataExtractor::class)->extract($path, BankStatementFormat::Pdf, $card);
    @unlink($path);

    expect($meta['endBalanceCents'])->toBe(-4500);
});
