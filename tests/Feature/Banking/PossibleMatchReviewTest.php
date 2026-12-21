<?php

use App\Actions\Banking\BulkCategorizeStatementLines;
use App\Actions\Banking\BulkSetStatementLineStatus;
use App\Actions\Banking\PairStatementTransfer;
use App\Actions\Banking\RecordStatementLine;
use App\Actions\Banking\ResolvePossibleMatch;
use App\Actions\Banking\SplitStatementLine;
use App\Enums\AccountSubtype;
use App\Enums\BankStatementImportStatus;
use App\Enums\PredefinedRole;
use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\PayrollCheque;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Banking\Import\StatementMatcher;
use App\Services\Banking\TransferPairMatcher;
use App\Services\Posting\JournalPoster;
use Livewire\Livewire;

/*
 * A statement line the import matched to an existing entry only tentatively
 * (same amount, another date) waits in For Review. It has to be confirmed or
 * rejected there: recording it as something new posts the money twice (#276).
 */

beforeEach(function () {
    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    $this->owner = actAsCompanyOwner($this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->card = Account::query()->where('subtype', AccountSubtype::CreditCard->value)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

function possibleMatchEntry(int $cents = 50000, string $date = '2026-01-10'): JournalEntry
{
    $entry = JournalEntry::create(['entry_no' => 'JE-'.fake()->unique()->numerify('######'), 'entry_date' => $date, 'memo' => 'Acme paid INV-7']);
    $entry->lines()->create(['account_id' => test()->bank->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0]);
    $entry->lines()->create(['account_id' => test()->income->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);
    app(JournalPoster::class)->post($entry->fresh('lines'));

    return $entry->fresh('lines');
}

/** A statement line a month after the entry, run through the real matcher. */
function possibleMatchLine(int $cents = 50000, string $date = '2026-02-10', bool $commit = true): BankStatementLine
{
    $import = BankStatementImport::factory()->create(['account_id' => test()->bank->id, 'status' => BankStatementImportStatus::Ready->value]);
    $line = BankStatementLine::factory()->create([
        'bank_statement_import_id' => $import->id, 'account_id' => test()->bank->id, 'txn_date' => $date,
        'amount_cents' => $cents, 'description' => 'ACME DEPOSIT', 'match_status' => StatementLineMatchStatus::Unmatched->value,
    ]);

    app(StatementMatcher::class)->match($import);

    if ($commit) {
        app(StatementImportCommitter::class)->commit($import->fresh(), null, true);
    }

    return $line->fresh();
}

function bankLineIdOf(JournalEntry $entry): int
{
    return (int) $entry->lines->firstWhere('account_id', test()->bank->id)->id;
}

it('shows the entry a possible match points at and offers no category', function () {
    $entry = possibleMatchEntry();
    $line = possibleMatchLine();

    expect($line->isPossibleMatch())->toBeTrue();

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->assertSeeHtml('data-state="possible-match"')
        ->assertSee($entry->entry_no)
        ->assertSee('Acme paid INV-7')
        ->assertSeeHtml('data-test="review-confirm-match"')
        ->assertSeeHtml('data-test="review-reject-match"')
        ->assertDontSeeHtml('data-test="review-accept"')
        ->assertDontSeeHtml('data-test="review-split"');
});

it('confirms the match, posting nothing and ticking the entry on the open reconciliation', function () {
    $entry = possibleMatchEntry();
    $line = possibleMatchLine();

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->call('confirmMatch', $line->id)
        ->assertDontSeeHtml('data-test="review-row"');

    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Matched)
        ->and(JournalEntry::count())->toBe(1)
        ->and(BankReconciliation::query()->inProgress()->firstOrFail()->markedLineIds())->toBe([bankLineIdOf($entry)]);
});

it('confirms a match before the import is finished, and the import then ticks it', function () {
    $entry = possibleMatchEntry();
    $line = possibleMatchLine(commit: false);

    app(ResolvePossibleMatch::class)->confirm($line);
    expect(BankReconciliation::count())->toBe(0);

    $rec = app(StatementImportCommitter::class)->commit($line->import()->firstOrFail());

    expect($rec->markedLineIds())->toBe([bankLineIdOf($entry)]);
});

it('rejects the match, after which the line is categorized like any other', function () {
    possibleMatchEntry();
    $line = possibleMatchLine();

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->call('rejectMatch', $line->id)
        ->assertSeeHtml('data-test="review-accept"')
        ->set("categories.{$line->id}", $this->income->id)
        ->call('accept', $line->id);

    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Created)
        ->and(JournalEntry::count())->toBe(2);
});

it('refuses to record a possible match as something new, whichever way it is tried', function () {
    possibleMatchEntry();
    $line = possibleMatchLine();
    $other = BankStatementLine::factory()->create([
        'bank_statement_import_id' => $line->bank_statement_import_id, 'account_id' => $this->card->id, 'txn_date' => '2026-02-10',
        'amount_cents' => -50000, 'match_status' => StatementLineMatchStatus::Unmatched->value,
    ]);

    Livewire::test('pages::banking.review', ['company' => $this->company])
        ->set("categories.{$line->id}", $this->income->id)
        ->call('accept', $line->id);

    $split = [['account_id' => $this->income->id, 'amount_cents' => 50000]];

    expect(fn () => app(RecordStatementLine::class)->handle($line, $this->income->id))->toThrow(PostingValidationException::class)
        ->and(fn () => app(SplitStatementLine::class)->handle($line, $split))->toThrow(PostingValidationException::class)
        ->and(fn () => app(BulkCategorizeStatementLines::class)->handle([$line->id], $this->income->id))->toThrow(PostingValidationException::class)
        ->and(fn () => app(PairStatementTransfer::class)->handle($other, $line))->toThrow(PostingValidationException::class)
        ->and(app(TransferPairMatcher::class)->candidates($this->company))->toBeEmpty()
        ->and($line->fresh()->isPossibleMatch())->toBeTrue()
        ->and(JournalEntry::count())->toBe(1);
});

it('will not confirm an entry that was voided since the import', function () {
    $entry = possibleMatchEntry();
    $line = possibleMatchLine();
    app(JournalPoster::class)->void($entry);

    expect(fn () => app(ResolvePossibleMatch::class)->confirm($line))->toThrow(PostingValidationException::class)
        ->and($line->fresh()->isPossibleMatch())->toBeTrue();

    app(ResolvePossibleMatch::class)->reject($line);
    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('will not let two statement lines take the same entry', function () {
    possibleMatchEntry();
    $first = possibleMatchLine();
    $second = possibleMatchLine(date: '2026-03-10');

    // An entry is suggested to one line at a time.
    expect($first->isPossibleMatch())->toBeTrue()
        ->and($second->match_status)->toBe(StatementLineMatchStatus::Unmatched);

    // Suggested to both by an earlier version, it goes to the one confirmed first.
    $second->forceFill(['match_status' => StatementLineMatchStatus::Suggested->value, 'matched_journal_line_id' => $first->matched_journal_line_id])->save();
    app(ResolvePossibleMatch::class)->confirm($first);

    expect(fn () => app(ResolvePossibleMatch::class)->confirm($second))->toThrow(PostingValidationException::class);
});

it('brings an excluded possible match back as a possible match', function () {
    possibleMatchEntry();
    $line = possibleMatchLine();
    $plain = BankStatementLine::factory()->create([
        'bank_statement_import_id' => $line->bank_statement_import_id, 'account_id' => $this->bank->id,
        'amount_cents' => 123, 'match_status' => StatementLineMatchStatus::Unmatched->value, 'matched_journal_line_id' => null,
    ]);
    $bulk = app(BulkSetStatementLineStatus::class);

    expect($bulk->exclude([$line->id, $plain->id]))->toBe(2)
        ->and($bulk->include([$line->id, $plain->id]))->toBe(2)
        ->and($line->fresh()->isPossibleMatch())->toBeTrue()
        ->and($plain->fresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('hides a payroll entry’s memo from a member who can’t open pay runs', function () {
    $entry = possibleMatchEntry();
    $entry->forceFill(['source_type' => PayrollCheque::class, 'source_id' => 1])->saveQuietly();
    $line = possibleMatchLine();

    $page = fn ($user) => Livewire::actingAs($user)->test('pages::banking.review', ['company' => $this->company])->instance()->possibleMatch($line->fresh());

    expect($page($this->owner)['memo'])->toBe('Acme paid INV-7')
        ->and($page(predefinedRoleMember($this->company, PredefinedRole::Banking)))->toMatchArray(['entry_id' => null, 'memo' => 'Payroll']);
});
