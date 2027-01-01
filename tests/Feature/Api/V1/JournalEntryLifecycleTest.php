<?php

use App\Actions\Accounting\ReverseJournalEntry;
use App\Enums\AccountSubtype;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\Classification;
use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Models\Deposit;
use App\Models\Fund;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Location;
use App\Support\Api\ProblemType;
use Carbon\CarbonImmutable;

beforeEach(function () {
    $this->company = Company::factory()->create();
    ['plaintext' => $plain] = CompanyApiKey::mint($this->company, 'Test');
    $this->h = ['Authorization' => "Bearer {$plain}"];

    app()->instance('current_company', $this->company);
    $this->debitAccount = Account::query()->where('subtype', AccountSubtype::Expense->value)->first();
    $this->creditAccount = Account::query()->where('subtype', AccountSubtype::Bank->value)->first();
    app()->forgetInstance('current_company');
});

afterEach(function () {
    app()->forgetInstance('current_company');
    app()->forgetInstance('current_api_key');
});

function journalPayload(array $overrides = []): array
{
    return array_merge([
        'entry_date' => '2026-05-20',
        'memo' => 'Test entry',
        'lines' => [
            ['account_id' => test()->debitAccount->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => test()->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 5000],
        ],
    ], $overrides);
}

it('lists journal entries with pagination meta', function () {
    $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->assertStatus(201);

    $this->getJson('/api/v1/journal-entries', $this->h)
        ->assertStatus(200)
        ->assertJsonStructure(['data', 'links', 'meta'])
        ->assertJsonPath('meta.total', 1);
});

it('shows a single journal entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $this->getJson("/api/v1/journal-entries/{$id}", $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.status', 'posted');
});

it('posts by default when storing', function () {
    $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'posted')
        ->assertJsonPath('data.is_posted', true);
});

it('creates a draft when post is false', function () {
    $response = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h);

    $response->assertStatus(201)->assertJsonPath('data.status', 'draft');
    expect($response->json('data.is_posted'))->toBeFalse();
});

it('auto-generates an entry number when omitted', function () {
    $no = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.entry_no');

    expect($no)->toStartWith('JE-');
});

it('rejects an unbalanced entry with 422', function () {
    $this->postJson('/api/v1/journal-entries', journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 5000, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 4000],
        ],
    ]), $this->h)->assertStatus(422);
});

it('edits a draft via update', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'memo' => 'Updated memo',
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 9900, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 9900],
        ],
    ]), $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.memo', 'Updated memo')
        ->assertJsonPath('data.total_debits_cents', 9900)
        ->assertJsonPath('data.status', 'draft');
});

it('overwrites a posted entry in place via update', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 12300, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 12300],
        ],
    ]), $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.total_debits_cents', 12300)
        ->assertJsonPath('data.status', 'posted');
});

it('rejects editing a source-linked entry with 409', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $entry = JournalEntry::withoutGlobalScopes()->find($id);
    $entry->update(['source_type' => Deposit::class, 'source_id' => 1]);

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'memo' => 'should not save',
    ]), $this->h)->assertStatus(409);

    expect(JournalEntry::withoutGlobalScopes()->find($id)->memo)->toBe('Test entry');
});

it('rejects overwriting a posted entry into an unbalanced state with 422', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 12300, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 99],
        ],
    ]), $this->h)->assertStatus(422);
});

it('rejects overwriting a posted entry whose bank line is reconciled with 422', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    app()->instance('current_company', $this->company);
    $rec = BankReconciliation::factory()->completed()->create([
        'company_id' => $this->company->id,
        'account_id' => $this->creditAccount->id,
        'statement_date' => '2026-05-31',
    ]);
    claimLinesForReconciliation($rec, JournalEntry::query()->findOrFail($id));
    app()->forgetInstance('current_company');

    $this->patchJson("/api/v1/journal-entries/{$id}", journalPayload([
        'lines' => [
            ['account_id' => $this->debitAccount->id, 'debit_cents' => 12300, 'credit_cents' => 0],
            ['account_id' => $this->creditAccount->id, 'debit_cents' => 0, 'credit_cents' => 12300],
        ],
    ]), $this->h)
        ->assertStatus(422)
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'reconciled bank line'));

    expect(JournalLine::query()->where('journal_entry_id', $id)->sum('debit_cents'))->toEqual(5000);
});

it('still allows the API to post a new entry dated inside a reconciled period', function () {
    BankReconciliation::factory()->completed()->create([
        'company_id' => $this->company->id,
        'account_id' => $this->creditAccount->id,
        'statement_date' => '2026-05-31',
    ]);

    $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)
        ->assertStatus(201)
        ->assertJsonPath('data.status', 'posted');
});

it('posts a draft via the post action', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $this->postJson("/api/v1/journal-entries/{$id}/post", [], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'posted');

    expect(JournalEntry::withoutGlobalScopes()->find($id)->is_posted)->toBeTrue();
});

it('voids a posted entry and writes a reversing entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)
        ->assertStatus(200)
        ->assertJsonPath('data.status', 'void');

    expect(JournalEntry::withoutGlobalScopes()->find($id)->voided_at)->not->toBeNull();
});

it('refuses a second way out of the books for an entry that is reversed or voided', function () {
    app()->instance('current_company', $this->company);
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    $original = JournalEntry::withoutGlobalScopes()->findOrFail($id);
    $reversals = collect(['2026-06-01', '2026-06-02'])->map(fn (string $date): JournalEntry => app(ReverseJournalEntry::class)->handle($original, CarbonImmutable::parse($date)));

    $this->postJson("/api/v1/journal-entries/{$reversals[0]->id}/post", [], $this->h)->assertStatus(200);
    assertApiProblem($this->postJson("/api/v1/journal-entries/{$reversals[1]->id}/post", [], $this->h), ProblemType::PostingRejected, 422,
        "Entry {$original->entry_no} has already been reversed by entry {$reversals[0]->entry_no}.");
    assertApiProblem($this->postJson("/api/v1/journal-entries/{$id}/void", [], $this->h), ProblemType::PostingRejected, 422,
        "Entry {$reversals[0]->entry_no} already reverses entry {$original->entry_no}. Void entry {$reversals[0]->entry_no} first.");

    $this->postJson("/api/v1/journal-entries/{$reversals[0]->id}/void", [], $this->h)->assertStatus(200);
    $this->postJson("/api/v1/journal-entries/{$id}/void", [], $this->h)->assertStatus(200);
    assertApiProblem($this->postJson("/api/v1/journal-entries/{$reversals[1]->id}/post", [], $this->h), ProblemType::PostingRejected, 422,
        "Entry {$original->entry_no} has been voided, so there is nothing left to reverse.");

    expect($this->debitAccount->fresh()->balance_cents)->toBe(0);
});

it('deletes a draft entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)->assertStatus(204);

    expect(JournalEntry::withoutGlobalScopes()->whereKey($id)->exists())->toBeFalse()
        ->and(JournalLine::withoutGlobalScopes()->where('journal_entry_id', $id)->exists())->toBeFalse();
});

it('refuses to delete a source-linked draft entry', function () {
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(['post' => false]), $this->h)->json('data.id');
    JournalEntry::withoutGlobalScopes()->whereKey($id)->update(['source_type' => Deposit::class, 'source_id' => 1]);

    $this->deleteJson("/api/v1/journal-entries/{$id}", [], $this->h)->assertStatus(422);

    expect(JournalEntry::withoutGlobalScopes()->whereKey($id)->exists())->toBeTrue();
});

it('returns 404 for another company\'s entry', function () {
    $other = Company::factory()->create();
    ['plaintext' => $otherPlain] = CompanyApiKey::mint($other, 'Other');

    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $this->getJson("/api/v1/journal-entries/{$id}", ['Authorization' => "Bearer {$otherPlain}"])
        ->assertStatus(404);
});

it('forbids writes with an accounting:read key', function () {
    ['plaintext' => $ro] = CompanyApiKey::mint($this->company, 'RO', null, ['accounting:read']);

    $this->getJson('/api/v1/journal-entries', ['Authorization' => "Bearer {$ro}"])->assertStatus(200);
    $this->postJson('/api/v1/journal-entries', journalPayload(), ['Authorization' => "Bearer {$ro}"])->assertStatus(403);
});

/**
 * A class, location and fund of a company's, as the fields a line carries.
 *
 * @return array{class_id: int, location_id: int, fund_id: int}
 */
function journalLineTags(Company $company): array
{
    app()->instance('current_company', $company);

    $tags = [
        'class_id' => Classification::create(['name' => 'Project A', 'is_active' => true])->id,
        'location_id' => Location::create(['name' => 'Head office', 'is_active' => true])->id,
        'fund_id' => Fund::create(['name' => 'Building fund', 'is_active' => true])->id,
    ];

    app()->forgetInstance('current_company');

    return $tags;
}

it('keeps a line\'s class, location and fund, and returns them (#552)', function (bool $post) {
    $tags = journalLineTags($this->company);
    $payload = journalPayload(['post' => $post]);
    $payload['lines'][0] += $tags;

    $created = $this->postJson('/api/v1/journal-entries', $payload, $this->h)->assertStatus(201);

    expect($created->json('data.lines.0'))->toMatchArray($tags)
        ->and($created->json('data.lines.1'))->toMatchArray(['class_id' => null, 'location_id' => null, 'fund_id' => null])
        ->and(JournalLine::query()->findOrFail($created->json('data.lines.0.id'))->only(array_keys($tags)))->toBe($tags);
})->with(['a draft' => false, 'a posted entry' => true]);

it('keeps the tags of an entry made in the web app when it is read and sent back (#552)', function () {
    $tags = journalLineTags($this->company);
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');
    JournalLine::query()->where('journal_entry_id', $id)->where('debit_cents', '>', 0)->update($tags);

    $read = $this->getJson("/api/v1/journal-entries/{$id}", $this->h)->assertOk()->json('data');

    $this->patchJson("/api/v1/journal-entries/{$id}", ['memo' => 'Only the memo changed'] + $read, $this->h)
        ->assertOk()
        ->assertJsonPath('data.memo', 'Only the memo changed')
        ->assertJsonPath('data.status', 'posted');

    expect(JournalLine::query()->where('journal_entry_id', $id)->where('debit_cents', '>', 0)->sole()->only(array_keys($tags)))->toBe($tags);
});

it('refuses another organization\'s class, location and fund on a line (#552)', function () {
    $foreign = journalLineTags(Company::factory()->create());
    $id = $this->postJson('/api/v1/journal-entries', journalPayload(), $this->h)->json('data.id');

    $payload = journalPayload();
    $payload['lines'][0] += $foreign;
    $fields = ['lines.0.class_id', 'lines.0.location_id', 'lines.0.fund_id'];

    $this->postJson('/api/v1/journal-entries', $payload, $this->h)->assertStatus(422)->assertJsonValidationErrors($fields);
    $this->patchJson("/api/v1/journal-entries/{$id}", $payload, $this->h)->assertStatus(422)->assertJsonValidationErrors($fields);
});
