<?php

use App\Actions\Charity\SaveDonationReceipt;
use App\Enums\AccountType;
use App\Enums\Activity;
use App\Enums\AuditAction;
use App\Enums\CompanyRole;
use App\Enums\DonationReceiptStatus;
use App\Enums\PermissionAction;
use App\Models\Account;
use App\Models\AccountingAuditLog;
use App\Models\Company;
use App\Models\DonationReceipt;
use App\Models\User;
use App\Services\Charity\DonationReceiptIssuer;
use App\Services\EditLocks\EditLockManager;
use App\Support\Access\Grant;
use Livewire\Livewire;

beforeEach(function () {
    $this->company = Company::factory()->create([
        'address_country' => 'CA',
        'organization_type' => 'charity',
        'charity_registration_number' => '123456789RR0001',
        'features_fundraising' => true,
        'fiscal_year_start_month' => 1,
    ]);
    app()->instance('current_company', $this->company);

    $this->user = User::factory()->create();
    $this->company->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->user);
});

afterEach(fn () => app()->forgetInstance('current_company'));

test('the donation receipt pages render for a registered charity', function () {
    Livewire::test('pages::donation-receipts.index', ['company' => $this->company])->assertOk();
    Livewire::test('pages::donation-receipts.form', ['company' => $this->company])->assertOk();
});

test('the donation receipt pages are gated to registered charities', function () {
    $forProfit = Company::factory()->create(['organization_type' => 'corporation', 'address_country' => 'CA', 'features_fundraising' => true]);
    $forProfit->members()->attach($this->user, ['role' => CompanyRole::Owner->value]);
    app()->instance('current_company', $forProfit);

    Livewire::test('pages::donation-receipts.index', ['company' => $forProfit])->assertStatus(403);
    Livewire::test('pages::donation-receipts.form', ['company' => $forProfit])->assertStatus(403);
});

test('the form creates a draft donation receipt and redirects to it', function () {
    Livewire::test('pages::donation-receipts.form', ['company' => $this->company])
        ->set('gift_type', 'cash')
        ->set('gift_date', '2026-03-01')
        ->set('amount', '250.00')
        ->set('advantage', '50.00')
        ->set('advantage_description', 'Gala dinner')
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect();

    $receipt = DonationReceipt::query()->latest('id')->first();
    expect($receipt)->not->toBeNull();
    expect($receipt->amount_cents)->toBe(25000);
    expect($receipt->advantage_cents)->toBe(5000);
    expect($receipt->eligible_amount_cents)->toBe(20000);
    expect($receipt->status)->toBe(DonationReceiptStatus::Draft);
});

test('the form rejects a zero gift amount', function () {
    Livewire::test('pages::donation-receipts.form', ['company' => $this->company])
        ->set('gift_date', '2026-03-01')
        ->set('amount', '0')
        ->call('save')
        ->assertHasErrors('amount');

    expect(DonationReceipt::query()->count())->toBe(0);
});

test('the show page issues a draft receipt and writes an audit log entry', function () {
    $receipt = DonationReceipt::factory()->create(['donor_name' => 'Jane Donor', 'amount_cents' => 10000, 'eligible_amount_cents' => 10000]);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->call('issue')
        ->assertHasNoErrors();

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Issued);
    expect(AccountingAuditLog::query()->where('action', 'donation_receipt.issued')->exists())->toBeTrue();
});

test('the show page surfaces a CRA validation failure as an error toast instead of issuing', function () {
    // Advantage equals the gift → eligible amount is zero → not issuable.
    $receipt = DonationReceipt::factory()->create([
        'amount_cents' => 10000,
        'advantage_cents' => 10000,
        'advantage_description' => 'Dinner',
        'eligible_amount_cents' => 0,
    ]);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt])
        ->call('issue');

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Draft);
});

test('the show page voids an issued receipt with a reason', function () {
    $receipt = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    app(DonationReceiptIssuer::class)->issue($receipt);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt->fresh()])
        ->set('voidReason', 'Donor requested correction')
        ->call('void')
        ->assertHasNoErrors();

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Void);
    expect($receipt->fresh()->void_reason)->toBe('Donor requested correction');
});

test('the show page offers Void on a draft receipt, with wording for a receipt never issued', function () {
    $draft = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft])
        ->assertSeeHtml('data-test="donation-receipt-void-button"')
        ->assertSeeHtml('data-test="void-draft-receipt-note"')
        ->assertSee(__('This receipt was never issued. Voiding it keeps its number on file as void, so the number is never used again, and the receipt can no longer be issued.'))
        ->assertDontSee(__('The serial number is retained on the record, as the CRA requires. Any in-kind GL entry is reversed.'));

    $issued = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    app(DonationReceiptIssuer::class)->issue($issued);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $issued->fresh()])
        ->assertSeeHtml('data-test="donation-receipt-void-button"')
        ->assertDontSeeHtml('data-test="void-draft-receipt-note"')
        ->assertSee(__('The serial number is retained on the record, as the CRA requires. Any in-kind GL entry is reversed.'));
});

test('voiding a draft receipt needs a reason', function () {
    $draft = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft])
        ->call('void')
        ->assertHasErrors(['voidReason' => 'required']);

    expect($draft->fresh()->status)->toBe(DonationReceiptStatus::Draft);
});

test('the show page voids a draft receipt, which keeps its number on file', function () {
    $draft = app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'Jane Donor', 'gift_type' => 'cash', 'gift_date' => '2026-03-01', 'amount_cents' => 10000, 'advantage_cents' => 0,
    ]);
    $number = $draft->receipt_no;

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft])
        ->set('voidReason', 'Entered twice')
        ->call('void')
        ->assertHasNoErrors()
        ->assertSet('voidReason', '')
        ->assertDontSeeHtml('data-test="donation-receipt-void-button"')
        ->assertDontSeeHtml('data-test="donation-receipt-issue-button"');

    $voided = $draft->fresh();
    $audit = AccountingAuditLog::query()->where('action', AuditAction::DonationReceiptVoided->value)->where('auditable_id', $draft->id)->sole();

    expect($voided->status)->toBe(DonationReceiptStatus::Void)
        ->and($voided->receipt_no)->toBe($number)
        ->and($voided->void_reason)->toBe('Entered twice')
        ->and($voided->voided_by_user_id)->toBe($this->user->id)
        ->and($voided->issued_date)->toBeNull()
        ->and($voided->journal_entry_id)->toBeNull()
        ->and($audit->payload['was_draft'])->toBeTrue()
        ->and($audit->payload['reason'])->toBe('Entered twice');

    // The number is spent: the next receipt takes the one after it.
    $next = app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'John Donor', 'gift_type' => 'cash', 'gift_date' => '2026-03-02', 'amount_cents' => 5000, 'advantage_cents' => 0,
    ]);

    expect($next->receipt_no)->not->toBe($number)
        ->and(DonationReceipt::query()->where('receipt_no', $number)->count())->toBe(1);

    // A voided draft can never be issued.
    expect(fn () => app(DonationReceiptIssuer::class)->issue($voided))->toThrow(InvalidArgumentException::class);
});

test('voiding an issued receipt still goes through the issued path', function () {
    $receipt = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    app(DonationReceiptIssuer::class)->issue($receipt);
    $number = $receipt->fresh()->receipt_no;

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt->fresh()])
        ->set('voidReason', 'Donor requested correction')
        ->call('void')
        ->assertHasNoErrors();

    $audit = AccountingAuditLog::query()->where('action', AuditAction::DonationReceiptVoided->value)->where('auditable_id', $receipt->id)->sole();

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Void)
        ->and($receipt->fresh()->receipt_no)->toBe($number)
        ->and($receipt->fresh()->issued_date)->not->toBeNull()
        ->and($audit->payload)->not->toHaveKey('was_draft');
});

test('voiding a draft receipt needs the Delete permission, as voiding an issued one does', function () {
    $draft = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    $clerk = grantedMember($this->company, [
        Activity::DonationReceipts->value => Grant::partial(PermissionAction::View, PermissionAction::Create, PermissionAction::Modify),
    ]);

    Livewire::actingAs($clerk)
        ->test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft])
        ->assertSeeHtml('data-test="donation-receipt-issue-button"')
        ->assertDontSeeHtml('data-test="donation-receipt-void-button"')
        ->set('voidReason', 'Not mine to void')
        ->call('void')
        ->assertForbidden();

    expect($draft->fresh()->status)->toBe(DonationReceiptStatus::Draft);
});

test('voiding a draft receipt waits while someone else is editing it', function () {
    $draft = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    $jane = editLockMember($this->company);
    app(EditLockManager::class)->acquire($draft, $jane);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft])
        ->set('voidReason', 'Entered twice')
        ->call('void');

    expect($draft->fresh()->status)->toBe(DonationReceiptStatus::Draft);
});

test('a draft void does not land on a receipt someone issued after the page loaded it', function () {
    $asset = Account::query()->where('type', AccountType::Asset->value)->orderBy('code')->firstOrFail();
    $income = Account::query()->where('type', AccountType::Income->value)->orderBy('code')->firstOrFail();
    $draft = app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'Jane Donor', 'gift_type' => 'in_kind', 'gift_date' => '2026-03-01', 'amount_cents' => 80000, 'advantage_cents' => 0,
        'in_kind_description' => 'Donated laptop', 'debit_account_id' => $asset->id, 'revenue_account_id' => $income->id,
    ]);

    $page = Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft])
        ->set('voidReason', 'Entered twice');

    // The next request loads the receipt while it is a draft, and someone
    // else's Issue commits before that request's Void runs.
    $issuedMeanwhile = false;
    DonationReceipt::retrieved(function (DonationReceipt $loaded) use (&$issuedMeanwhile, $draft): void {
        if (! $issuedMeanwhile && $loaded->id === $draft->id) {
            $issuedMeanwhile = true;
            app(DonationReceiptIssuer::class)->issue(DonationReceipt::query()->findOrFail($draft->id));
        }
    });

    $page->call('void')
        ->assertHasNoErrors()
        ->assertDispatched('toast-show', fn (string $event, array $params) => str_contains($params['slots']['text'] ?? '', $draft->receipt_no))
        ->assertSeeHtml('data-test="donation-receipt-reissue-button"')
        ->assertDontSeeHtml('data-test="void-draft-receipt-note"');

    $current = $draft->fresh();

    // Still issued, with the entry it posted on the books: a draft void
    // reverses nothing, so it must not be the one to cancel this receipt.
    expect($issuedMeanwhile)->toBeTrue()
        ->and($current->status)->toBe(DonationReceiptStatus::Issued)
        ->and($current->void_reason)->toBeNull()
        ->and($current->journalEntry->is_posted)->toBeTrue()
        ->and($current->journalEntry->isVoided())->toBeFalse()
        ->and(AccountingAuditLog::query()->where('action', AuditAction::DonationReceiptVoided->value)->exists())->toBeFalse();
});

test('an issue does not revive a receipt someone voided after the page loaded it', function () {
    $asset = Account::query()->where('type', AccountType::Asset->value)->orderBy('code')->firstOrFail();
    $income = Account::query()->where('type', AccountType::Income->value)->orderBy('code')->firstOrFail();
    $draft = app(SaveDonationReceipt::class)->handle([
        'donor_name' => 'Jane Donor', 'gift_type' => 'in_kind', 'gift_date' => '2026-03-01', 'amount_cents' => 80000, 'advantage_cents' => 0,
        'in_kind_description' => 'Donated laptop', 'debit_account_id' => $asset->id, 'revenue_account_id' => $income->id,
    ]);

    $page = Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $draft]);

    $voidedMeanwhile = false;
    DonationReceipt::retrieved(function (DonationReceipt $loaded) use (&$voidedMeanwhile, $draft): void {
        if (! $voidedMeanwhile && $loaded->id === $draft->id) {
            $voidedMeanwhile = true;
            app(DonationReceiptIssuer::class)->voidDraft(DonationReceipt::query()->findOrFail($draft->id), 'Entered twice');
        }
    });

    $page->call('issue')
        ->assertDispatched('toast-show', fn (string $event, array $params) => str_contains($params['slots']['text'] ?? '', $draft->receipt_no))
        ->assertDontSeeHtml('data-test="donation-receipt-issue-button"');

    $current = $draft->fresh();

    expect($voidedMeanwhile)->toBeTrue()
        ->and($current->status)->toBe(DonationReceiptStatus::Void)
        ->and($current->issued_date)->toBeNull()
        ->and($current->journal_entry_id)->toBeNull()
        ->and(AccountingAuditLog::query()->where('action', AuditAction::DonationReceiptIssued->value)->exists())->toBeFalse();
});

test('the show page reissues an issued receipt as a fresh draft', function () {
    $receipt = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    app(DonationReceiptIssuer::class)->issue($receipt);

    Livewire::test('pages::donation-receipts.show', ['company' => $this->company, 'donationReceipt' => $receipt->fresh()])
        ->call('reissue')
        ->assertRedirect();

    expect($receipt->fresh()->status)->toBe(DonationReceiptStatus::Void);
    expect(DonationReceipt::query()->where('reissued_from_id', $receipt->id)->where('status', 'draft')->exists())->toBeTrue();
});

test('the print route returns the receipt PDF for an issued receipt', function () {
    $receipt = DonationReceipt::factory()->create(['amount_cents' => 10000, 'eligible_amount_cents' => 10000]);
    app(DonationReceiptIssuer::class)->issue($receipt);

    $this->get(route('donation-receipts.print', ['company' => $this->company, 'donationReceipt' => $receipt->fresh()]))
        ->assertOk()
        ->assertHeader('content-type', 'application/pdf');
});
