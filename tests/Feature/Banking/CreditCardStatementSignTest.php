<?php

use App\Enums\AccountSubtype;
use App\Enums\BankStatementImportStatus;
use App\Enums\CompanyRole;
use App\Models\Account;
use App\Models\BankImportProfile;
use App\Models\BankStatementImport;
use App\Models\Company;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');

    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);

    $user = User::factory()->create();
    $this->company->members()->attach($user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($user);

    $this->card = Account::query()->where('subtype', AccountSubtype::CreditCard->value)->orderBy('code')->firstOrFail();
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();

    // An AMEX export: charges positive, the payment negative, no running balance.
    $this->amexCsv = "Date,Description,Amount\n"
        ."12/01/2026,COFFEE SHOP,38.00\n"
        ."11/27/2026,ONLINE PAYMENT - THANK YOU,-738.99\n"
        ."11/25/2026,HARDWARE STORE,70.00\n"
        ."11/21/2026,AIRLINE,679.98\n";
});

afterEach(fn () => app()->forgetInstance('current_company'));

function uploadCardStatement(Account $account, string $csv): mixed
{
    return Livewire::test('pages::banking.import', ['company' => test()->company])
        ->set('account_id', $account->id)
        ->set('upload', UploadedFile::fake()->createWithContent('activity.csv', $csv))
        ->call('startImport');
}

it('asks how a card file signs charges, suggesting positive when most amounts are', function () {
    $component = uploadCardStatement($this->card, $this->amexCsv);

    $import = BankStatementImport::query()->latest('id')->firstOrFail();

    expect($import->status)->toBe(BankStatementImportStatus::NeedsMapping)
        ->and($import->parse_meta['confirm_card_sign'])->toBeTrue();

    $component->assertSee('How does this file show card charges?')
        ->assertSet('mapping.amountColumn', 'Amount')
        ->assertSetStrict('mapping.flipSign', '1')
        ->assertSet('saveProfile', true)
        ->call('applyMapping');

    $import->refresh();

    expect($import->status)->toBe(BankStatementImportStatus::Ready)
        ->and($import->lines()->where('description', 'COFFEE SHOP')->value('amount_cents'))->toBe(-3800)
        ->and($import->lines()->where('description', 'ONLINE PAYMENT - THANK YOU')->value('amount_cents'))->toBe(73899);
});

it('remembers the answer, so the next file with the same columns imports straight away', function () {
    uploadCardStatement($this->card, $this->amexCsv)->call('applyMapping');

    expect(BankImportProfile::query()->count())->toBe(1);

    BankStatementImport::query()->latest('id')->firstOrFail()->delete();

    uploadCardStatement($this->card, "Date,Description,Amount\n12/05/2026,BOOKSTORE,12.50\n");

    $next = BankStatementImport::query()->latest('id')->firstOrFail();

    expect($next->status)->toBe(BankStatementImportStatus::Ready)
        ->and($next->lines()->value('amount_cents'))->toBe(-1250);
});

it('suggests negative charges when most amounts in the file are negative', function () {
    uploadCardStatement($this->card, "Date,Description,Amount\n2026-12-01,COFFEE,-38.00\n2026-12-02,GROCER,-52.10\n2026-12-03,PAYMENT,400.00\n")
        ->assertSetStrict('mapping.flipSign', '0')
        ->call('applyMapping');

    expect(BankStatementImport::query()->latest('id')->firstOrFail()->lines()->where('description', 'COFFEE')->value('amount_cents'))->toBe(-3800);
});

it('asks for a card file with a running balance too, since it usually shows the amount owed', function () {
    uploadCardStatement($this->card, "Date,Description,Amount,Balance\n2026-12-01,COFFEE,38.00,38.00\n2026-12-02,BOOKS,12.00,50.00\n")
        ->assertSetStrict('mapping.flipSign', '1')
        ->call('applyMapping');

    expect(BankStatementImport::query()->latest('id')->firstOrFail()->lines()->where('description', 'COFFEE')->value('amount_cents'))->toBe(-3800);
});

it('does not ask for a bank account or for separate charge and payment columns', function (string $which, string $csv) {
    uploadCardStatement($which === 'bank' ? $this->bank : $this->card, $csv);

    expect(BankStatementImport::query()->latest('id')->firstOrFail()->status)->toBe(BankStatementImportStatus::Ready);
})->with([
    'bank account' => ['bank', "Date,Description,Amount\n2026-12-01,COFFEE,-38.00\n2026-12-02,PAY,1000.00\n"],
    'card with debit and credit columns' => ['card', "Date,Description,Debit,Credit\n2026-12-01,COFFEE,38.00,\n2026-12-02,PAYMENT,,400.00\n"],
]);

it('hands the flip-the-sign checkbox a boolean, since it shows the text "0" as ticked', function (bool $flipSign) {
    BankStatementImport::create([
        'account_id' => $this->bank->id,
        'source_format' => 'csv',
        'original_filename' => 'activity.csv',
        'status' => BankStatementImportStatus::NeedsMapping,
        'parse_meta' => [
            'headers' => ['Date', 'Description', 'Amount'],
            'sample_rows' => [],
            'suggested_mapping' => ['amountMode' => 'single', 'dateColumn' => 'Date', 'descriptionColumns' => ['Description'], 'amountColumn' => 'Amount', 'flipSign' => $flipSign],
        ],
    ]);

    Livewire::test('pages::banking.import', ['company' => $this->company])
        ->set('account_id', $this->bank->id)
        ->assertSee('This column is positive for withdrawals (flip the sign)')
        ->assertSetStrict('mapping.flipSign', $flipSign);
})->with(['flipped' => true, 'not flipped' => false]);
