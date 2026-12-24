<?php

use App\Enums\AccountSubtype;
use App\Enums\BankReconciliationStatus;
use App\Enums\DepositStatus;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Deposit;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Posting\DepositPoster;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->plain = $plain;

    app()->instance('current_company', $this->company);
    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->first();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function recAuthHeader(): array
{
    return ['Authorization' => 'Bearer '.test()->plain];
}

function recPayload(array $overrides = []): array
{
    return array_merge([
        'account_id' => test()->bank->id,
        'statement_date' => '2026-05-31',
        'ending_balance_cents' => 0,
    ], $overrides);
}

/**
 * Post a deposit into the bank account so there is a clearable journal line.
 * Returns [depositId, bankJournalLineId, amountCents].
 */
function postBankDeposit(int $amountCents): array
{
    app()->instance('current_company', test()->company);

    $deposit = Deposit::create([
        'bank_account_id' => test()->bank->id,
        'deposit_no' => 'DEP-'.uniqid(),
        'deposit_date' => '2026-05-15',
        'status' => DepositStatus::Draft,
    ]);
    $deposit->lines()->create([
        'account_id' => test()->income->id,
        'description' => 'Sale',
        'amount_cents' => $amountCents,
        'line_order' => 0,
    ]);
    $deposit->refresh();
    $deposit->recalculateAmount();
    app(DepositPoster::class)->post($deposit);

    $entry = $deposit->fresh()->journalEntry;
    $bankLineId = (int) JournalLine::query()
        ->where('journal_entry_id', $entry->id)
        ->where('account_id', test()->bank->id)
        ->value('id');

    app()->forgetInstance('current_company');

    return [$deposit->id, $bankLineId, $amountCents];
}

it('lists reconciliations with pagination meta', function () {
    $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())->assertStatus(201);

    $this->getJson('/api/v1/bank-reconciliations', recAuthHeader())
        ->assertStatus(200)
        ->assertJsonStructure(['data', 'links', 'meta'])
        ->assertJsonPath('meta.total', 1);
});

it('shows a single reconciliation', function () {
    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())->json('data.id');

    $this->getJson("/api/v1/bank-reconciliations/{$id}", recAuthHeader())
        ->assertStatus(200)
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.status', 'in_progress');
});

it('begins an in-progress reconciliation via store', function () {
    $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'in_progress')
        ->assertJsonPath('data.ending_balance_cents', 0);
});

it('rejects a second in-progress reconciliation on the same account', function () {
    $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())->assertStatus(201);

    $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())
        ->assertStatus(422);
});

it('marks lines via update and completes when balanced', function () {
    [, $bankLineId, $amount] = postBankDeposit(12345);

    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload([
        'ending_balance_cents' => $amount,
    ]), recAuthHeader())->json('data.id');

    $this->patchJson("/api/v1/bank-reconciliations/{$id}", [
        'marked_line_ids' => [$bankLineId],
    ], recAuthHeader())
        ->assertStatus(200)
        ->assertJsonPath('data.marked_line_ids', [$bankLineId]);

    $this->postJson("/api/v1/bank-reconciliations/{$id}/complete", [], recAuthHeader())
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'completed');

    expect(BankReconciliation::withoutGlobalScopes()->find($id)->status)
        ->toBe(BankReconciliationStatus::Completed);
});

it('refuses to mark a line another reconciliation cleared, or one that is not posted', function () {
    [, $cleared, $amount] = postBankDeposit(12345);
    $first = $this->postJson('/api/v1/bank-reconciliations', recPayload(['ending_balance_cents' => $amount]), recAuthHeader())->json('data.id');
    $this->patchJson("/api/v1/bank-reconciliations/{$first}", ['marked_line_ids' => [$cleared]], recAuthHeader())->assertOk();
    $this->postJson("/api/v1/bank-reconciliations/{$first}/complete", [], recAuthHeader())->assertOk();

    [, $open] = postBankDeposit(500);
    $draft = JournalEntry::withoutGlobalScopes()->create(['company_id' => $this->company->id, 'entry_no' => 'JE-DRAFT', 'entry_date' => '2026-06-01']);
    $draftLine = $draft->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 700, 'credit_cents' => 0, 'line_order' => 0]);
    $second = $this->postJson('/api/v1/bank-reconciliations', recPayload(['statement_date' => '2026-06-30']), recAuthHeader())->json('data.id');

    foreach ([$cleared, $draftLine->id] as $refused) {
        $this->patchJson("/api/v1/bank-reconciliations/{$second}", ['marked_line_ids' => [$open, $refused]], recAuthHeader())
            ->assertStatus(422)
            ->assertJsonValidationErrors('marked_line_ids.1');
    }

    $this->patchJson("/api/v1/bank-reconciliations/{$second}", ['marked_line_ids' => [$open]], recAuthHeader())->assertOk();
    expect(JournalLine::query()->find($cleared)->bank_reconciliation_id)->toBe($first);
});

it('refuses to cancel a reconciliation whose service charge is in a closed period', function () {
    app()->instance('current_company', $this->company);
    $charges = Account::query()->where('code', '6010')->firstOrFail();
    app()->forgetInstance('current_company');

    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload([
        'service_charge' => ['cents' => 1500, 'account_id' => $charges->id],
    ]), recAuthHeader())->json('data.id');
    $this->company->forceFill(['lock_date' => '2026-05-31'])->save();

    $this->deleteJson("/api/v1/bank-reconciliations/{$id}", [], recAuthHeader())
        ->assertStatus(422)
        ->assertJsonPath('type', fn (string $type): bool => str_ends_with($type, 'period-locked'));
    expect(BankReconciliation::withoutGlobalScopes()->find($id))->not->toBeNull();

    $this->company->forceFill(['lock_date' => null])->save();
    $this->deleteJson("/api/v1/bank-reconciliations/{$id}", [], recAuthHeader())->assertStatus(204);

    $reversal = JournalEntry::withoutGlobalScopes()->where('company_id', $this->company->id)->whereNotNull('reverses_entry_id')->sole();
    expect($reversal->entry_date->toDateString())->toBe('2026-05-31');
});

it('returns 422 when completing an out-of-balance reconciliation', function () {
    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload([
        'ending_balance_cents' => 99999,
    ]), recAuthHeader())->json('data.id');

    $this->postJson("/api/v1/bank-reconciliations/{$id}/complete", [], recAuthHeader())
        ->assertStatus(422);
});

it('cancels an in-progress reconciliation via destroy', function () {
    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())->json('data.id');

    $this->deleteJson("/api/v1/bank-reconciliations/{$id}", [], recAuthHeader())->assertStatus(204);

    expect(BankReconciliation::withoutGlobalScopes()->find($id))->toBeNull();
});

it('returns 404 for another company\'s reconciliation', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');

    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())->json('data.id');

    $this->getJson("/api/v1/bank-reconciliations/{$id}", ['Authorization' => "Bearer {$otherPlain}"])
        ->assertStatus(404);
});

it('forbids writes with a banking:read key', function () {
    ['plaintext' => $readPlain] = CompanyApiKey::mint($this->company, 'Read', null, ['banking:read']);

    $this->getJson('/api/v1/bank-reconciliations', ['Authorization' => "Bearer {$readPlain}"])->assertStatus(200);

    $this->postJson('/api/v1/bank-reconciliations', recPayload(), ['Authorization' => "Bearer {$readPlain}"])
        ->assertStatus(403);
});

it('checks a long list of marked lines in a few queries, naming each one it refuses', function () {
    $open = array_map(fn (int $amount): int => postBankDeposit($amount)[1], [100, 200]);
    $offAccount = JournalLine::query()->where('account_id', $this->income->id)->value('id');
    $id = $this->postJson('/api/v1/bank-reconciliations', recPayload(), recAuthHeader())->json('data.id');

    DB::enableQueryLog();
    $this->patchJson("/api/v1/bank-reconciliations/{$id}", ['marked_line_ids' => [...$open, $offAccount, 'x', ...range(900000, 906000)]], recAuthHeader())
        ->assertStatus(422)
        ->assertJsonMissingValidationErrors(['marked_line_ids.0', 'marked_line_ids.1'])
        ->assertJsonPath('errors', fn (array $errors): bool => $errors['marked_line_ids.2'] === ['The selected marked_line_ids.2 is invalid.']
            && $errors['marked_line_ids.3'] === ['The marked_line_ids.3 field must be an integer.']
            && count($errors) === 6003);
    expect(count(DB::getQueryLog()))->toBeLessThan(40);
    DB::disableQueryLog();

    $this->patchJson("/api/v1/bank-reconciliations/{$id}", ['marked_line_ids' => $open], recAuthHeader())
        ->assertOk()->assertJsonPath('data.marked_line_ids', $open);
});
