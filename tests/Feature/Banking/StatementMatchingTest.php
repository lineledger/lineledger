<?php

use App\Actions\Accounting\SaveJournalEntry;
use App\Actions\Banking\BulkCategorizeStatementLines;
use App\Actions\Banking\PairStatementTransfer;
use App\Actions\Banking\RecordStatementLine;
use App\Actions\Banking\ResolvePossibleMatch;
use App\Actions\Banking\SaveCheque;
use App\Actions\Banking\SplitStatementLine;
use App\Enums\AccountSubtype;
use App\Enums\BankStatementFormat;
use App\Enums\BankStatementImportStatus;
use App\Enums\StatementLineMatchStatus;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\Attachment;
use App\Models\BankReconciliation;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Banking\Import\LateMatchFinder;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Banking\Import\StatementImportProcessor;
use App\Services\Banking\Import\StatementImportUndoer;
use App\Services\Posting\ChequePoster;
use App\Services\Posting\JournalPoster;
use App\Services\Reconciliation\BankReconciliationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\ShowsLocks;

/*
 * Which statement lines are new, which were seen before, and which entry in the
 * books each one is. Every bank transaction is recorded once, and an entry in
 * the books belongs to one statement line.
 */

beforeEach(function () {
    Storage::fake('local');

    $this->company = Company::factory()->create();
    app()->instance('current_company', $this->company);
    actAsCompanyOwner($this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->orderBy('code')->firstOrFail();
    $this->card = Account::query()->where('subtype', AccountSubtype::CreditCard->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
});

afterEach(fn () => app()->forgetInstance('current_company'));

/** An entry in the books; returns its bank line. Negative cents are a withdrawal. */
function statementMatchingEntry(int $cents, string $date): JournalLine
{
    $entry = JournalEntry::create(['entry_no' => 'JE-'.fake()->unique()->numerify('######'), 'entry_date' => $date]);
    $bankLine = $entry->lines()->create(['account_id' => test()->bank->id, 'debit_cents' => max($cents, 0), 'credit_cents' => max(-$cents, 0), 'line_order' => 0]);
    $entry->lines()->create(['account_id' => test()->expense->id, 'debit_cents' => max(-$cents, 0), 'credit_cents' => max($cents, 0), 'line_order' => 1]);
    app(JournalPoster::class)->post($entry->refresh());

    return $bankLine->fresh();
}

/**
 * Upload a statement and match it.
 *
 * @param  list<array{0: string, 1: string, 2: string, 3?: string}>  $rows  date, description, amount[, bank's own id]
 */
function statementMatchingImport(array $rows): BankStatementImport
{
    $account = test()->bank;
    $ofx = isset($rows[0][3]);

    $content = $ofx
        ? "OFXHEADER:100\nDATA:OFXSGML\n\n<OFX><BANKMSGSRSV1><STMTTRNRS><STMTRS><CURDEF>CAD<BANKTRANLIST>"
            .implode('', array_map(fn (array $r): string => '<STMTTRN><DTPOSTED>'.str_replace('-', '', $r[0])."<TRNAMT>{$r[2]}<FITID>{$r[3]}<NAME>{$r[1]}</STMTTRN>", $rows))
            .'</BANKTRANLIST></STMTRS></STMTTRNRS></BANKMSGSRSV1></OFX>'
        : "Date,Description,Amount\n".implode("\n", array_map(fn (array $r): string => implode(',', $r), $rows))."\n";

    $import = BankStatementImport::create([
        'account_id' => $account->id,
        'source_format' => $ofx ? BankStatementFormat::Ofx->value : BankStatementFormat::Csv->value,
        'original_filename' => $ofx ? 'statement.ofx' : 'statement.csv',
        'status' => BankStatementImportStatus::Uploaded->value,
    ]);

    $path = "attachments/{$account->company_id}/bank_statement_imports/{$import->id}/".Str::ulid().($ofx ? '.ofx' : '.csv');
    Storage::disk('local')->put($path, $content);

    $attachment = Attachment::create([
        'attachable_type' => $import->getMorphClass(), 'attachable_id' => $import->id, 'disk' => 'local', 'path' => $path,
        'original_filename' => $import->original_filename, 'mime_type' => 'text/plain', 'size_bytes' => strlen($content),
    ]);
    $import->update(['attachment_id' => $attachment->id]);

    app(StatementImportProcessor::class)->process($import->fresh());

    return $import->fresh();
}

/** Pick a category for every line with no match, as the review screen does. */
function statementMatchingCategorize(BankStatementImport $import): BankStatementImport
{
    $import->lines()->where('match_status', StatementLineMatchStatus::Unmatched->value)
        ->update(['match_status' => StatementLineMatchStatus::Created->value, 'suggested_account_id' => test()->expense->id]);

    return $import->fresh();
}

function statementMatchingCommit(BankStatementImport $import): BankReconciliation
{
    return app(StatementImportCommitter::class)->commit($import->fresh());
}

/** @return list<string> */
function statementMatchingStatuses(BankStatementImport $import): array
{
    return $import->lines()->orderBy('txn_date')->orderBy('id')->get()->map(fn (BankStatementLine $l): string => $l->match_status->value)->all();
}

const TWO_COFFEES = [['2026-01-03', 'COFFEE SHOP', '-4.50'], ['2026-01-03', 'COFFEE SHOP', '-4.50']];

// ---- The same transaction twice on one statement ----

it('keeps two identical transactions on one statement as two', function () {
    $import = statementMatchingImport(TWO_COFFEES);

    expect($import->line_count)->toBe(2)
        ->and($import->duplicate_count)->toBe(0)
        ->and(statementMatchingStatuses($import))->toBe(['unmatched', 'unmatched']);

    $rec = statementMatchingCommit(statementMatchingCategorize($import));

    expect($rec->markedLineIds())->toHaveCount(2)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(-900);
});

it('matches two identical transactions to the two entries already in the books', function () {
    $booked = [statementMatchingEntry(-450, '2026-01-03')->id, statementMatchingEntry(-450, '2026-01-03')->id];
    $import = statementMatchingImport(TWO_COFFEES);

    expect($import->matched_count)->toBe(2)
        ->and($import->lines()->pluck('matched_journal_line_id')->all())->toEqualCanonicalizing($booked);
});

it('recognizes every repeated transaction when the file is imported again', function () {
    statementMatchingCommit(statementMatchingCategorize(statementMatchingImport(TWO_COFFEES)));

    $again = statementMatchingImport([...TWO_COFFEES, ['2026-01-04', 'LUNCH', '-12.00']]);

    expect($again->duplicate_count)->toBe(2)
        ->and(statementMatchingStatuses($again))->toBe(['duplicate', 'duplicate', 'unmatched']);

    // A third import still counts two coffees, not four.
    statementMatchingCommit(statementMatchingCategorize($again));
    $third = statementMatchingImport([...TWO_COFFEES, TWO_COFFEES[0]]);

    expect(statementMatchingStatuses($third))->toBe(['duplicate', 'duplicate', 'unmatched']);
});

it('keeps the second transaction when an earlier statement held only the first', function () {
    statementMatchingCommit(statementMatchingCategorize(statementMatchingImport([TWO_COFFEES[0]])));

    expect(statementMatchingStatuses(statementMatchingImport(TWO_COFFEES)))->toBe(['duplicate', 'unmatched']);
});

it('offers the repeat an older version skipped when its file is imported again', function () {
    $old = statementMatchingImport(TWO_COFFEES);
    $skipped = $old->lines()->orderByDesc('id')->first();
    $skipped->forceFill(['match_status' => StatementLineMatchStatus::Duplicate->value])->save();
    statementMatchingCategorize($old)->forceFill(['status' => BankStatementImportStatus::Committed->value])->save();

    expect(statementMatchingStatuses(statementMatchingImport(TWO_COFFEES)))->toBe(['duplicate', 'unmatched']);
});

it('treats the bank’s own id as one transaction however often it is listed', function () {
    $rows = [['2026-01-03', 'COFFEE SHOP', '-4.50', 'FIT-1'], ['2026-01-03', 'COFFEE SHOP', '-4.50', 'FIT-1'], ['2026-01-03', 'COFFEE SHOP', '-4.50', 'FIT-2']];
    $first = statementMatchingImport($rows);

    expect(statementMatchingStatuses($first))->toBe(['unmatched', 'duplicate', 'unmatched']);

    statementMatchingCommit(statementMatchingCategorize($first));

    expect(statementMatchingStatuses(statementMatchingImport($rows)))->toBe(['duplicate', 'duplicate', 'duplicate']);
});

it('brings a transaction back as new once the import that recorded it is undone', function () {
    $first = statementMatchingCategorize(statementMatchingImport([TWO_COFFEES[0]]));
    statementMatchingCommit($first);
    $second = statementMatchingImport([TWO_COFFEES[0], ['2026-01-05', 'LUNCH', '-12.00']]);
    expect(statementMatchingStatuses($second))->toBe(['duplicate', 'unmatched']);

    app(StatementImportUndoer::class)->undo($first->fresh());
    statementMatchingCategorize($second);

    // The coffee is on no other statement now, so it is asked about, not skipped.
    expect(fn () => statementMatchingCommit($second))->toThrow(PostingValidationException::class)
        ->and(statementMatchingStatuses($second))->toBe(['unmatched', 'created'])
        ->and($second->fresh()->isCommitted())->toBeFalse();

    statementMatchingCommit(statementMatchingCategorize($second));
    expect((int) $this->bank->fresh()->balance_cents)->toBe(-1650);
});

// ---- Two statements waiting at once ----

it('records a shared transaction once when two overlapping statements were waiting', function () {
    $january = statementMatchingCategorize(statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50'], ['2026-01-12', 'FUEL', '-40.00']]));
    $both = statementMatchingCategorize(statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50'], ['2026-02-02', 'LUNCH', '-12.00']]));

    statementMatchingCommit($both);
    $rec = statementMatchingCommit($january);

    expect(JournalLine::query()->where('account_id', $this->bank->id)->where('credit_cents', 450)->count())->toBe(1)
        ->and($rec->markedLineIds())->toHaveCount(3)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(-5650)
        ->and($january->fresh()->duplicate_count)->toBe(1)
        ->and($january->fresh()->created_count)->toBe(1);
});

it('says how many lines another statement had already brought in', function () {
    $january = statementMatchingCategorize(statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50']]));
    statementMatchingCommit(statementMatchingCategorize(statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50'], ['2026-02-02', 'LUNCH', '-12.00']])));

    Livewire::test('pages::banking.import', ['company' => $this->company])
        ->assertSet('importId', $january->id)
        ->call('commitImport')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => str_contains(json_encode($params), '1 line was skipped'));
});

it('refuses to add a line from For Review that another statement already recorded', function () {
    $waiting = statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50'], ['2026-01-30', 'COFFEE SHOP', '-4.50']]);
    statementMatchingCommit(statementMatchingCategorize(statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50']])));
    [$first, $second] = $waiting->lines()->orderBy('id')->get()->all();

    // One of the two is the one already recorded, so the other may be added.
    app(RecordStatementLine::class)->handle($first, $this->expense->id);

    $split = [['account_id' => $this->expense->id, 'amount_cents' => 450]];
    $received = BankStatementLine::factory()->create([
        'bank_statement_import_id' => $waiting->id, 'account_id' => $this->card->id, 'txn_date' => '2026-01-30', 'amount_cents' => 450,
    ]);

    expect(fn () => app(RecordStatementLine::class)->handle($second, $this->expense->id))->toThrow(PostingValidationException::class, 'already added from another statement')
        ->and(fn () => app(SplitStatementLine::class)->handle($second, $split))->toThrow(PostingValidationException::class)
        ->and(fn () => app(BulkCategorizeStatementLines::class)->handle([$second->id], $this->expense->id))->toThrow(PostingValidationException::class)
        ->and(fn () => app(PairStatementTransfer::class)->handle($second, $received))->toThrow(PostingValidationException::class)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(-900);
});

it('finishes an import whose lines were partly added in For Review first', function () {
    $import = statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50'], ['2026-02-02', 'LUNCH', '-12.00']]);
    $coffee = $import->lines()->where('amount_cents', -450)->firstOrFail();

    app(RecordStatementLine::class)->handle($coffee, $this->expense->id);
    $rec = statementMatchingCommit(statementMatchingCategorize($import));

    expect($rec->markedLineIds())->toHaveCount(2)
        ->and($import->fresh()->created_count)->toBe(2)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(-1650);
});

it('will not commit one statement twice from two pages that both show it waiting', function () {
    $import = statementMatchingCategorize(statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50']]));
    [$one, $two] = [BankStatementImport::find($import->id), BankStatementImport::find($import->id)];

    app(StatementImportCommitter::class)->commit($one);

    expect(fn () => app(StatementImportCommitter::class)->commit($two))->toThrow(PostingValidationException::class)
        ->and((int) $this->bank->fresh()->balance_cents)->toBe(-450);
});

// ---- One entry in the books, one statement line ----

it('does not match an entry that an earlier statement already took', function () {
    $netflix = statementMatchingEntry(-5000, '2026-01-30');
    $first = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);
    expect($first->lines()->first()->matched_journal_line_id)->toBe($netflix->id);
    statementMatchingCommit($first);

    // A different charge of the same amount, not in the books yet.
    $spotify = statementMatchingImport([['2026-02-02', 'SPOTIFY', '-50.00']])->lines()->first();

    expect($spotify->match_status)->toBe(StatementLineMatchStatus::Unmatched)
        ->and($spotify->matched_journal_line_id)->toBeNull();
});

it('leaves an entry to the waiting statement that matched it, unless both show the same transaction', function () {
    $netflix = statementMatchingEntry(-5000, '2026-01-30');
    statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);

    $other = statementMatchingImport([['2026-02-02', 'SPOTIFY', '-50.00']])->lines()->first();
    $same = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00', 'FIT-9']])->lines()->first();

    expect($other->matched_journal_line_id)->toBeNull()
        ->and($same->matched_journal_line_id)->toBe($netflix->id);
});

it('still matches an entry ticked by hand on the open reconciliation', function () {
    $booked = statementMatchingEntry(-5000, '2026-01-30');
    $service = app(BankReconciliationService::class);
    $service->toggleMark($service->begin($this->bank, CarbonImmutable::parse('2026-01-31'), -5000), $booked->id);

    $import = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);

    expect($import->matched_count)->toBe(1)
        ->and(statementMatchingCommit($import)->markedLineIds())->toBe([$booked->id]);
});

it('offers each nearby entry to one line, closest dates first', function () {
    $early = statementMatchingEntry(-5000, '2026-01-11');
    $late = statementMatchingEntry(-5000, '2026-01-13');

    $import = statementMatchingImport([['2026-01-10', 'VENDOR A', '-50.00'], ['2026-01-12', 'VENDOR B', '-50.00']]);

    expect($import->lines()->orderBy('txn_date')->pluck('matched_journal_line_id')->all())->toBe([$early->id, $late->id])
        ->and(statementMatchingStatuses($import))->toBe(['suggested', 'suggested']);
});

it('gives a lone entry to the line closest in date and leaves the other to be added', function (string $first, string $second, string $booked, array $expected) {
    statementMatchingEntry(-5000, $booked);

    $import = statementMatchingImport([[$first, 'VENDOR A', '-50.00'], [$second, 'VENDOR B', '-50.00']]);

    expect(statementMatchingStatuses($import))->toBe($expected);
})->with([
    'within a few days' => ['2026-01-10', '2026-01-12', '2026-01-13', ['unmatched', 'matched']],
    'on another date' => ['2026-01-10', '2026-01-25', '2026-02-10', ['unmatched', 'suggested']],
]);

it('takes an entry from a mere suggestion when a later statement matches it outright', function () {
    $rent = statementMatchingEntry(-100000, '2026-02-10');
    $january = statementMatchingImport([['2026-01-10', 'RENT', '-1000.00']]);
    statementMatchingCommit($january);
    expect($january->lines()->first()->isPossibleMatch())->toBeTrue();

    $february = statementMatchingImport([['2026-02-10', 'RENT', '-1000.00']]);
    expect($february->lines()->first()->matched_journal_line_id)->toBe($rent->id);
    statementMatchingCommit($february);

    $line = $january->lines()->first();
    expect($line->match_status)->toBe(StatementLineMatchStatus::Unmatched)
        ->and($line->matched_journal_line_id)->toBeNull();
});

it('suggests an entry to one transaction, though a second copy of the statement may show it too', function () {
    $rent = statementMatchingEntry(-100000, '2026-02-10');
    statementMatchingImport([['2026-01-10', 'RENT', '-1000.00']]);

    $copy = statementMatchingImport([['2026-01-10', 'RENT.COM', '-1000.00', 'FIT-9']])->lines()->first();
    $other = statementMatchingImport([['2026-01-12', 'SUPPLIER', '-1000.00']])->lines()->first();

    expect($copy->matched_journal_line_id)->toBe($rent->id)
        ->and($other->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('offers one entry recorded later to one of two identical waiting lines, however often it looks', function () {
    $import = statementMatchingImport(TWO_COFFEES);
    statementMatchingCommit($import);
    statementMatchingEntry(-450, '2026-01-03');

    expect(app(LateMatchFinder::class)->run())->toBe(1)
        ->and(app(LateMatchFinder::class)->run())->toBe(0)
        ->and(statementMatchingStatuses($import))->toBe(['suggested', 'unmatched']);
});

it('does not confirm a possible match on the import screen once another line has the entry', function () {
    $rent = statementMatchingEntry(-100000, '2026-02-10');
    $import = statementMatchingImport([['2026-01-10', 'RENT', '-1000.00']]);
    $line = $import->lines()->first();

    $other = BankStatementImport::factory()->committed()->create(['account_id' => $this->bank->id]);
    BankStatementLine::factory()->create([
        'bank_statement_import_id' => $other->id, 'account_id' => $this->bank->id, 'amount_cents' => -100000,
        'match_status' => StatementLineMatchStatus::Matched->value, 'matched_journal_line_id' => $rent->id,
    ]);

    Livewire::test('pages::banking.import', ['company' => $this->company])->call('confirm', $line->id);

    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched)
        ->and($line->fresh()->matched_journal_line_id)->toBeNull();
});

it('brings a skipped line back as it was, or as new when its entry was taken meanwhile', function () {
    $sure = statementMatchingEntry(-5000, '2026-01-10');
    $unsure = statementMatchingEntry(-7000, '2026-03-10');
    $taken = statementMatchingEntry(-9000, '2026-01-10');
    $import = statementMatchingImport([['2026-01-10', 'A', '-50.00'], ['2026-01-10', 'B', '-70.00'], ['2026-01-10', 'C', '-90.00']]);
    [$a, $b, $c] = $import->lines()->orderBy('id')->get()->all();

    $page = Livewire::test('pages::banking.import', ['company' => $this->company])
        ->call('ignore', $a->id)->call('ignore', $b->id)->call('ignore', $c->id);

    $other = BankStatementImport::factory()->committed()->create(['account_id' => $this->bank->id]);
    BankStatementLine::factory()->create([
        'bank_statement_import_id' => $other->id, 'account_id' => $this->bank->id, 'amount_cents' => -9000,
        'match_status' => StatementLineMatchStatus::Matched->value, 'matched_journal_line_id' => $taken->id,
    ]);

    $page->call('restore', $a->id)->call('restore', $b->id)->call('restore', $c->id);

    expect(statementMatchingStatuses($import))->toBe(['matched', 'suggested', 'unmatched'])
        ->and($import->lines()->orderBy('id')->pluck('matched_journal_line_id')->all())->toBe([$sure->id, $unsure->id, null]);
});

it('asks again about a match whose entry another statement took before the import', function () {
    statementMatchingEntry(-5000, '2026-01-30');
    $csv = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);
    $ofx = statementMatchingImport([['2026-01-30', 'NETFLIX.COM', '-50.00', 'FIT-9']]);

    statementMatchingCommit($csv);

    expect(fn () => statementMatchingCommit($ofx))->toThrow(PostingValidationException::class)
        ->and($ofx->fresh()->isCommitted())->toBeFalse()
        ->and($ofx->lines()->first()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('asks again about a match whose entry was voided before the import', function () {
    $booked = statementMatchingEntry(-5000, '2026-01-30');
    $import = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);
    app(JournalPoster::class)->void($booked->journalEntry);

    expect(fn () => statementMatchingCommit($import))->toThrow(PostingValidationException::class)
        ->and($import->lines()->first()->match_status)->toBe(StatementLineMatchStatus::Unmatched);

    // Once the person has seen it, the line can wait in For Review.
    statementMatchingCommit($import);
    expect($import->fresh()->isCommitted())->toBeTrue();
});

it('offers an entry recorded later to the waiting line closest in date', function () {
    $import = statementMatchingImport([['2026-01-10', 'VENDOR A', '-50.00'], ['2026-01-12', 'VENDOR B', '-50.00']]);
    statementMatchingCommit($import);
    $booked = statementMatchingEntry(-5000, '2026-01-12');

    expect(app(LateMatchFinder::class)->run())->toBe(1)
        ->and($import->lines()->orderBy('txn_date')->pluck('matched_journal_line_id')->all())->toBe([null, $booked->id]);
});

// ---- An entry edited after a statement line was matched to it ----

/** Save an entry again, as the journal form does: every line is written anew. */
function statementMatchingResave(JournalLine $bankLine, int $cents): JournalLine
{
    $entry = $bankLine->journalEntry;
    app(SaveJournalEntry::class)->handle(['entry_no' => $entry->entry_no, 'entry_date' => $entry->entry_date->toDateString(), 'memo' => 'Corrected', 'lines' => [
        ['account_id' => test()->expense->id, 'debit_cents' => -$cents],
        ['account_id' => test()->bank->id, 'credit_cents' => -$cents],
    ]], $entry->fresh());

    return $entry->lines()->where('account_id', test()->bank->id)->firstOrFail();
}

it('keeps a match when its entry is edited while the statement waits', function () {
    $booked = statementMatchingEntry(-5000, '2026-01-10');
    $import = statementMatchingImport([['2026-01-10', 'RENT', '-50.00']]);

    $edited = statementMatchingResave($booked, -5000);

    expect($edited->id)->not->toBe($booked->id)
        ->and($import->lines()->first()->matched_journal_line_id)->toBe($edited->id)
        ->and(statementMatchingCommit($import)->markedLineIds())->toBe([$edited->id]);
});

it('keeps an imported line’s entry when it is edited, so no other transaction is matched to it', function () {
    $booked = statementMatchingEntry(-5000, '2026-01-30');
    $import = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);
    statementMatchingCommit($import);
    $edited = statementMatchingResave($booked, -5000);

    $spotify = statementMatchingImport([['2026-02-02', 'SPOTIFY', '-50.00']])->lines()->first();

    expect($import->lines()->first()->matched_journal_line_id)->toBe($edited->id)
        ->and($spotify->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

it('keeps the match of a document that is edited in place', function () {
    $cheque = app(SaveCheque::class)->handle([
        'bank_account_id' => $this->bank->id, 'cheque_no' => '101', 'cheque_date' => '2026-01-10', 'payee_name' => 'Landlord',
        'lines' => [['account_id' => $this->expense->id, 'amount_cents' => 5000, 'description' => 'Rent']],
    ]);
    app(ChequePoster::class)->post($cheque);
    $import = statementMatchingImport([['2026-01-10', 'CHEQUE 101', '-50.00']]);
    expect($import->matched_count)->toBe(1);

    app(ChequePoster::class)->repost($cheque->fresh());

    $line = $import->lines()->first();
    expect($line->matchedJournalLine?->journal_entry_id)->toBe($cheque->fresh()->journal_entry_id)
        ->and(statementMatchingCommit($import)->markedLineIds())->toBe([$line->matched_journal_line_id]);
});

it('rewrites the lines of a posted entry only through the journal poster', function () {
    $direct = collect(File::allFiles(app_path()))
        ->reject(fn (SplFileInfo $file): bool => $file->getFilename() === 'JournalPoster.php')
        ->filter(fn (SplFileInfo $file): bool => str_contains((string) file_get_contents($file->getPathname()), '$entry->lines()->delete()'))
        ->map(fn (SplFileInfo $file): string => $file->getFilename())->values()->all();

    expect($direct)->toBe([]);
});

// ---- A statement left waiting while its month was reconciled ----

it('does not tick a line another reconciliation has already cleared', function () {
    $deposit = statementMatchingEntry(10000, '2026-01-05');
    $import = statementMatchingImport([['2026-01-05', 'DEPOSIT', '100.00']]);
    expect($import->matched_count)->toBe(1);

    // January is reconciled by hand in the meantime.
    $service = app(BankReconciliationService::class);
    $january = $service->complete($service->toggleMark($service->begin($this->bank, CarbonImmutable::parse('2026-01-31'), 10000), $deposit->id));

    $next = statementMatchingCommit($import);

    expect($next->markedLineIds())->toBe([])
        ->and($service->clearedBalanceCents($next))->toBe(10000)
        ->and($deposit->fresh()->bank_reconciliation_id)->toBe($january->id)
        // Still this transaction, so importing the file again skips it.
        ->and(statementMatchingStatuses($import))->toBe(['matched'])
        ->and(statementMatchingStatuses(statementMatchingImport([['2026-01-05', 'DEPOSIT', '100.00']])))->toBe(['duplicate']);
});

it('keeps a line on the reconciliation that cleared it, however another one came to tick it', function () {
    $deposit = statementMatchingEntry(10000, '2026-01-05');
    $draft = JournalEntry::create(['entry_no' => 'JE-DRAFT', 'entry_date' => '2026-01-06']);
    $draftLine = $draft->lines()->create(['account_id' => $this->bank->id, 'debit_cents' => 700, 'credit_cents' => 0, 'line_order' => 0]);

    $service = app(BankReconciliationService::class);
    $january = $service->complete($service->toggleMark($service->begin($this->bank, CarbonImmutable::parse('2026-01-31'), 10000), $deposit->id));
    $february = $service->begin($this->bank, CarbonImmutable::parse('2026-02-28'), 10000);

    expect(fn () => $service->toggleMark($february, $deposit->id))->toThrow(PostingValidationException::class)
        ->and(fn () => $service->toggleMark($february, $draftLine->id))->toThrow(PostingValidationException::class)
        ->and($service->markLines($february, [$deposit->id, $draftLine->id])->markedLineIds())->toBe([]);

    // One ticked by an earlier version: not counted, and not taken over.
    $february->forceFill(['marked_line_ids' => [$deposit->id]])->save();
    expect($service->clearedBalanceCents($february))->toBe(10000);

    $done = $service->complete($february);
    expect($done->markedLineIds())->toBe([])
        ->and($deposit->fresh()->bank_reconciliation_id)->toBe($january->id);
});

// ---- Two people at once ----

it('adds a line once when two requests hold it', function (string $way) {
    $line = statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50']])->lines()->firstOrFail();
    $received = BankStatementLine::factory()->create([
        'bank_statement_import_id' => BankStatementImport::factory()->create(['account_id' => $this->card->id])->id,
        'account_id' => $this->card->id, 'txn_date' => '2026-01-30', 'amount_cents' => 450,
    ]);
    $add = fn () => match ($way) {
        'accept' => app(RecordStatementLine::class)->handle($line->fresh(), $this->expense->id),
        'split' => app(SplitStatementLine::class)->handle($line->fresh(), [['account_id' => $this->expense->id, 'amount_cents' => 450]]),
        'transfer' => app(PairStatementTransfer::class)->handle($line->fresh(), $received->fresh()),
    };
    [$stale, $staleReceived] = [BankStatementLine::find($line->id), BankStatementLine::find($received->id)];
    $add();

    $again = [
        fn () => app(RecordStatementLine::class)->handle(clone $stale, $this->expense->id),
        fn () => app(SplitStatementLine::class)->handle(clone $stale, [['account_id' => $this->expense->id, 'amount_cents' => 450]]),
        fn () => app(PairStatementTransfer::class)->handle(clone $stale, clone $staleReceived),
    ];

    foreach ($again as $second) {
        expect($second)->toThrow(PostingValidationException::class);
    }

    expect(app(BulkCategorizeStatementLines::class)->handle([$line->id], $this->expense->id))->toBe(0)
        ->and(JournalEntry::count())->toBe(1);
})->with(['accept', 'split', 'transfer']);

it('locks the bank account and then the line before it adds, matches or imports anything', function (string $way) {
    statementMatchingEntry(-100000, '2026-02-10');
    $import = statementMatchingImport([['2026-01-30', 'COFFEE SHOP', '-4.50'], ['2026-01-10', 'RENT', '-1000.00']]);
    $coffee = $import->lines()->where('amount_cents', -450)->firstOrFail();
    $rent = $import->lines()->where('amount_cents', -100000)->firstOrFail();

    if ($way === 'import') {
        statementMatchingCategorize($import);
    }

    ShowsLocks::inQueryLog();
    DB::enableQueryLog();

    match ($way) {
        'accept' => app(RecordStatementLine::class)->handle($coffee, $this->expense->id),
        'split' => app(SplitStatementLine::class)->handle($coffee, [['account_id' => $this->expense->id, 'amount_cents' => 450]]),
        'bulk' => app(BulkCategorizeStatementLines::class)->handle([$coffee->id], $this->expense->id),
        'confirm' => app(ResolvePossibleMatch::class)->confirm($rent),
        'import' => statementMatchingCommit($import),
    };

    $locked = collect(DB::getRawQueryLog())->pluck('raw_query')
        ->filter(fn (string $sql): bool => str_contains($sql, 'for update'))
        ->map(fn (string $sql): string => preg_match('/from ["`](\w+)["`]/', $sql, $m) === 1 ? $m[1] : '')
        ->intersect(['accounts', 'bank_statement_lines'])->values();

    expect($locked->first())->toBe('accounts')
        ->and($locked->search('bank_statement_lines'))->toBeGreaterThan(0);
})->with(['accept', 'split', 'bulk', 'confirm', 'import']);

it('does not add a line that was matched to the books after the page loaded', function () {
    $booked = statementMatchingEntry(-5000, '2026-01-02');
    $import = statementMatchingImport([['2026-01-30', 'NETFLIX', '-50.00']]);
    statementMatchingCommit($import);

    // One request rejects the match and starts to categorize, the other confirms it.
    $stale = $import->lines()->firstOrFail()->forceFill(['match_status' => StatementLineMatchStatus::Unmatched->value]);
    app(ResolvePossibleMatch::class)->confirm(BankStatementLine::find($stale->id));

    expect(fn () => app(RecordStatementLine::class)->handle($stale, $this->expense->id))->toThrow(PostingValidationException::class, 'already in your books')
        ->and(BankReconciliation::query()->inProgress()->firstOrFail()->markedLineIds())->toBe([$booked->id])
        ->and(JournalEntry::count())->toBe(1);
});
