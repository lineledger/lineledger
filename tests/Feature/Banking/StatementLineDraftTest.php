<?php

use App\Actions\Banking\BulkCategorizeStatementLines;
use App\Actions\Banking\ConfirmStatementLineSuggestions;
use App\Actions\Banking\RecordStatementLine;
use App\Actions\Banking\ResolvePossibleMatch;
use App\Actions\Banking\SaveStatementLineDraft;
use App\Actions\Banking\SplitStatementLine;
use App\Actions\Lists\DeleteListRecord;
use App\Enums\AccountSubtype;
use App\Enums\Activity;
use App\Enums\BankRuleMatchType;
use App\Enums\BankStatementImportStatus;
use App\Enums\PermissionAction;
use App\Enums\StatementLineMatchStatus;
use App\Enums\StatementSuggestionSource;
use App\Exceptions\Posting\PostingValidationException;
use App\Models\Account;
use App\Models\BankReconciliation;
use App\Models\BankRule;
use App\Models\BankStatementImport;
use App\Models\BankStatementLine;
use App\Models\Classification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Deposit;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Services\Banking\Import\BankRuleEngine;
use App\Services\Banking\Import\LateMatchFinder;
use App\Services\Banking\Import\StatementImportCommitter;
use App\Services\Deletion\TransactionDeleter;
use App\Services\Posting\JournalPoster;
use App\Support\Access\Grant;
use Livewire\Livewire;

/*
 * Classes, drafts and the description to post on imported bank lines (#554),
 * on the For Review feed, the import wizard and the actions behind them.
 */

beforeEach(function () {
    $this->company = Company::factory()->create(['features_classes' => true]);
    $this->actingAs(actAsCompanyOwner($this->company));
    app()->instance('current_company', $this->company);

    $this->bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->where('is_active', true)->orderBy('code')->firstOrFail();
    $this->income = Account::query()->where('subtype', AccountSubtype::Income->value)->orderBy('code')->firstOrFail();
    $this->expense = Account::query()->where('subtype', AccountSubtype::Expense->value)->orderBy('code')->firstOrFail();
    $this->projectA = Classification::create(['name' => 'Project A', 'is_active' => true]);
    $this->projectB = Classification::create(['name' => 'Project B', 'is_active' => true]);
    $this->import = BankStatementImport::factory()->create(['account_id' => $this->bank->id]);

    $this->line = fn (int $cents, array $more = []): BankStatementLine => BankStatementLine::factory()->create([
        'bank_statement_import_id' => $this->import->id,
        'account_id' => $this->bank->id,
        'txn_date' => '2026-06-10',
        'amount_cents' => $cents,
        'description' => 'E-TRANSFER 0042',
        ...$more,
    ]);

    // Another organization's class, which nothing here may use.
    $this->foreignClass = function (): Classification {
        $other = Company::factory()->create(['features_classes' => true]);
        app()->instance('current_company', $other);
        $class = Classification::create(['name' => 'Not ours', 'is_active' => true]);
        app()->instance('current_company', $this->company);

        return $class;
    };

    $this->review = fn () => Livewire::test('pages::banking.review', ['company' => $this->company])->assertOk();
    $this->wizard = function () {
        $this->import->forceFill(['status' => BankStatementImportStatus::Ready->value])->save();

        return Livewire::test('pages::banking.import', ['company' => $this->company])->set('account_id', $this->bank->id)->assertSet('importId', $this->import->id);
    };
});

afterEach(fn () => app()->forgetInstance('current_company'));

// ---- classes -----------------------------------------------------------------

it('posts the class to the category side of the entry, and never to the bank side', function (int $cents, bool $withVendor) {
    $line = ($this->line)($cents);
    $vendor = $withVendor ? Contact::factory()->vendor()->create() : null;

    $entry = app(RecordStatementLine::class)->handle($line, $cents > 0 ? $this->income->id : $this->expense->id, $vendor?->id, classId: $this->projectA->id);

    expect($entry->lines()->where('account_id', $this->bank->id)->pluck('class_id')->all())->toBe([null])
        ->and($entry->lines()->where('account_id', '!=', $this->bank->id)->pluck('class_id')->all())->toBe([$this->projectA->id])
        ->and($line->fresh()->suggested_class_id)->toBe($this->projectA->id);

    if ($withVendor) {
        expect(Expense::query()->firstOrFail()->lines()->value('class_id'))->toBe($this->projectA->id);
    }
})->with([
    'money in' => [10000, false],
    'money out' => [-10000, false],
    'an expense to a vendor' => [-10000, true],
]);

it('tracks each part of a split under its own class', function (int $cents, string $document) {
    $line = ($this->line)($cents);
    $account = $cents > 0 ? $this->income->id : $this->expense->id;

    app(SplitStatementLine::class)->handle($line, [
        ['account_id' => $account, 'amount_cents' => 6000, 'class_id' => $this->projectA->id],
        ['account_id' => $account, 'amount_cents' => 3000, 'class_id' => $this->projectB->id],
        ['account_id' => $account, 'amount_cents' => 1000],
    ]);

    $byClass = JournalLine::query()->where('account_id', $account)->get()->mapWithKeys(fn (JournalLine $l): array => [$l->class_id ?? 0 => $l->debit_cents + $l->credit_cents])->all();

    expect($document::query()->firstOrFail()->lines()->orderBy('id')->pluck('class_id')->all())->toBe([$this->projectA->id, $this->projectB->id, null])
        ->and($byClass)->toEqual([$this->projectA->id => 6000, $this->projectB->id => 3000, 0 => 1000]);
})->with([
    'money in' => [10000, Deposit::class],
    'money out' => [-10000, Expense::class],
]);

it('refuses another organization\'s class, and posts nothing', function () {
    $class = ($this->foreignClass)();
    $line = ($this->line)(-10000);

    expect(fn () => app(RecordStatementLine::class)->handle($line, $this->expense->id, classId: $class->id))->toThrow(PostingValidationException::class, 'That class no longer exists')
        ->and(fn () => app(SplitStatementLine::class)->handle($line, [['account_id' => $this->expense->id, 'amount_cents' => 10000, 'class_id' => $class->id]]))->toThrow(PostingValidationException::class, 'That class no longer exists')
        ->and(JournalEntry::count())->toBe(0);

    ($this->review)()->set("lineClass.{$line->id}", $class->id)->assertSet("lineClass.{$line->id}", '');
    expect($line->fresh()->suggested_class_id)->toBeNull();
});

it('leaves the class out once the organization stops using classes', function () {
    $line = ($this->line)(10000, ['suggested_class_id' => $this->projectA->id]);
    $this->company->update(['features_classes' => false]);

    ($this->review)()->assertDontSeeHtml('data-test="review-class"')->set("categories.{$line->id}", $this->income->id)->call('accept', $line->id);

    expect($line->fresh()->created_journal_entry_id)->not->toBeNull()
        ->and(JournalLine::query()->whereNotNull('class_id')->count())->toBe(0);
});

it('offers classes in For Review and posts the one picked', function () {
    $retired = Classification::create(['name' => 'Retired project', 'is_active' => false]);
    $line = ($this->line)(10000);

    $page = ($this->review)()->assertSeeHtml('data-test="review-class"')->assertSee('Project A')->assertDontSee('Retired project')
        ->set("lineClass.{$line->id}", $this->projectA->id);
    expect($line->fresh()->suggested_class_id)->toBe($this->projectA->id);

    // One it was given before the class was made inactive still shows, and posts.
    $line->forceFill(['suggested_class_id' => $retired->id])->save();
    $page = ($this->review)()->assertSee('Retired project')->set("categories.{$line->id}", $this->income->id)->call('accept', $line->id);

    expect(JournalLine::query()->where('account_id', $this->income->id)->value('class_id'))->toBe($retired->id);
});

it('splits in For Review by class, starting from the row\'s', function () {
    $line = ($this->line)(-10000, ['suggested_class_id' => $this->projectA->id]);

    ($this->review)()->call('openSplit', $line->id)
        ->assertSeeHtml('data-test="split-class"')
        ->assertSet('splits.0.class_id', $this->projectA->id)
        ->call('addSplit')
        ->assertSet('splits.1.class_id', $this->projectA->id)
        ->set('splits.0.account_id', $this->expense->id)->set('splits.0.amount', '70.00')
        ->set('splits.1.account_id', $this->expense->id)->set('splits.1.amount', '30.00')->set('splits.1.class_id', $this->projectB->id)
        ->call('saveSplit')->assertHasNoErrors();

    expect(Expense::query()->firstOrFail()->lines()->orderBy('id')->pluck('class_id')->all())->toBe([$this->projectA->id, $this->projectB->id]);
});

it('categorizes several lines to one class, or keeps each line\'s own', function () {
    $own = ($this->line)(10000, ['suggested_class_id' => $this->projectB->id]);
    $none = ($this->line)(20000);
    $classOf = fn (BankStatementLine $line): ?int => JournalLine::query()->where('journal_entry_id', $line->fresh()->created_journal_entry_id)->where('account_id', $this->income->id)->value('class_id');

    ($this->review)()->set('selected', [$own->id, $none->id])->assertSeeHtml('data-test="bulk-class"')->set('bulkCategory', $this->income->id)->call('bulkCategorize');
    expect($classOf($own))->toBe($this->projectB->id)->and($classOf($none))->toBeNull();

    $third = ($this->line)(30000, ['suggested_class_id' => $this->projectB->id]);
    ($this->review)()->set('selected', [$third->id])->set('bulkCategory', $this->income->id)->set('bulkClassId', $this->projectA->id)->call('bulkCategorize');
    expect($classOf($third))->toBe($this->projectA->id);

    expect(fn () => app(BulkCategorizeStatementLines::class)->handle([($this->line)(40000)->id], $this->income->id, null, ($this->foreignClass)()->id))->toThrow(PostingValidationException::class);
});

it('doesn\'t stop a class from being deleted, and stays a draft without it', function () {
    $line = ($this->line)(10000, ['suggested_class_id' => $this->projectA->id, 'drafted_at' => now()]);
    $this->projectA->update(['is_active' => false]);

    app(DeleteListRecord::class)->handle($this->projectA->fresh());

    expect(Classification::query()->whereKey($this->projectA->id)->exists())->toBeFalse()
        ->and($line->fresh()->suggested_class_id)->toBeNull()
        ->and($line->fresh()->isDraft())->toBeTrue();
});

// ---- the description to post ---------------------------------------------------

it('posts the description someone gave the line, and keeps the bank\'s', function (int $cents, bool $withVendor) {
    $line = ($this->line)($cents);

    ($this->review)()->call('saveLineMemo', $line->id, '  Deposit for the spring fair ')
        ->assertSee('Deposit for the spring fair')->assertSee('Bank: E-TRANSFER 0042');

    $line->refresh();
    expect($line->memo)->toBe('Deposit for the spring fair')->and($line->description)->toBe('E-TRANSFER 0042');

    $entry = app(RecordStatementLine::class)->handle($line, $this->expense->id, $withVendor ? Contact::factory()->vendor()->create()->id : null);

    // An expense's entry is headed with the payee; its own memo is the description.
    expect($withVendor ? Expense::query()->firstOrFail()->memo : $entry->memo)->toBe('Deposit for the spring fair')
        ->and($entry->lines()->where('account_id', $this->expense->id)->value('memo'))->toBe('Deposit for the spring fair');
})->with(['a journal entry' => [10000, false], 'an expense' => [-10000, true]]);

it('goes back to the bank\'s description when cleared, and cuts one that is too long', function () {
    $line = ($this->line)(10000, ['memo' => 'Something else']);
    $page = ($this->review)();

    $page->call('saveLineMemo', $line->id, '   ');
    expect($line->fresh()->memo)->toBeNull()->and($line->fresh()->bookDescription())->toBe('E-TRANSFER 0042');

    $page->call('saveLineMemo', $line->id, 'E-TRANSFER 0042');
    expect($line->fresh()->memo)->toBeNull();

    $page->call('saveLineMemo', $line->id, str_repeat('é', 400));
    expect($line->fresh()->memo)->toBe(str_repeat('é', 255));
});

// ---- drafts ----------------------------------------------------------------------

it('saves a draft in For Review: out of the ledger, still there with its choices, and postable', function () {
    $line = ($this->line)(-10000);
    $vendor = Contact::factory()->vendor()->create(['display_name' => 'Hall rental']);

    ($this->review)()
        ->set("categories.{$line->id}", $this->expense->id)
        ->set("lineClass.{$line->id}", $this->projectA->id)
        ->call('selectLineContact', $line->id, $vendor->id)
        ->call('saveLineMemo', $line->id, 'Hall for the spring fair')
        ->call('saveDraft', $line->id)
        ->assertSeeHtml('data-state="draft"')
        ->assertSeeHtml('data-test="review-draft"');

    $line->refresh();
    expect($line->isDraft())->toBeTrue()
        ->and($line->match_status)->toBe(StatementLineMatchStatus::Unmatched)
        ->and($line->suggested_account_id)->toBe($this->expense->id)
        ->and($line->suggestion_source)->toBe(StatementSuggestionSource::User)
        ->and($line->hasUnconfirmedSuggestion())->toBeFalse()
        ->and(JournalEntry::count())->toBe(0);

    // Another day, another visit: everything is as it was left, and can change.
    ($this->review)()
        ->assertSet("categories.{$line->id}", $this->expense->id)
        ->assertSet("lineClass.{$line->id}", $this->projectA->id)
        ->assertSee('Hall for the spring fair')
        ->assertSee('Hall rental')
        ->set("lineClass.{$line->id}", $this->projectB->id)
        ->call('accept', $line->id);

    $expense = Expense::query()->firstOrFail();
    expect($expense->payee_contact_id)->toBe($vendor->id)
        ->and($expense->memo)->toBe('Hall for the spring fair')
        ->and($expense->lines()->value('class_id'))->toBe($this->projectB->id)
        ->and($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Created)
        ->and($line->fresh()->drafted_at)->toBeNull();
});

it('lists only the drafts when asked', function () {
    ($this->line)(10000, ['description' => 'NOT A DRAFT']);
    $page = ($this->review)()->assertDontSeeHtml('data-test="review-drafts-only"');

    ($this->line)(20000, ['description' => 'A DRAFT', 'drafted_at' => now()]);
    $page = ($this->review)()->assertSeeHtml('data-test="review-drafts-only"')->assertSee('Drafts only (1)')
        ->set('draftsOnly', true)->assertSee('A DRAFT')->assertDontSee('NOT A DRAFT');

    $page->set('draftsOnly', false)->assertSee('NOT A DRAFT');
});

it('refuses a draft of a line that is in the books, set aside or a possible match, or to a category it can\'t use', function () {
    $save = app(SaveStatementLineDraft::class);
    $receivable = Account::query()->where('subtype', AccountSubtype::AccountsReceivable->value)->firstOrFail();

    $posted = ($this->line)(10000);
    $entry = app(RecordStatementLine::class)->handle($posted, $this->income->id);

    expect(fn () => $save->handle($posted, $this->income->id))->toThrow(PostingValidationException::class, 'already been added')
        ->and(fn () => $save->handle(($this->line)(1, ['match_status' => StatementLineMatchStatus::Duplicate]), null))->toThrow(PostingValidationException::class, 'already in your books')
        ->and(fn () => $save->handle(($this->line)(2, ['match_status' => StatementLineMatchStatus::Ignored]), null))->toThrow(PostingValidationException::class, 'set aside')
        ->and(fn () => $save->handle(($this->line)(3, ['match_status' => StatementLineMatchStatus::Suggested, 'matched_journal_line_id' => $entry->lines()->value('id')]), null))->toThrow(PostingValidationException::class, 'may already be in your books')
        ->and(fn () => $save->handle(($this->line)(4), $receivable->id))->toThrow(PostingValidationException::class, 'not available')
        ->and(fn () => $save->handle(($this->line)(5), $this->bank->id))->toThrow(PostingValidationException::class, 'other than the bank account itself')
        ->and(BankStatementLine::query()->drafts()->count())->toBe(0);
});

it('is not filled in by a bank rule, nor confirmed along with the suggestions', function () {
    $draft = ($this->line)(-10000, ['drafted_at' => now()]);
    $other = ($this->line)(-20000);
    BankRule::query()->create(['name' => 'Transfers', 'match_type' => BankRuleMatchType::Contains->value, 'match_pattern' => 'E-TRANSFER', 'action_account_id' => $this->expense->id, 'priority' => 0, 'is_active' => true]);

    expect(app(BankRuleEngine::class)->apply($this->import))->toBe(1)
        ->and($draft->fresh()->suggested_account_id)->toBeNull()
        ->and($other->fresh()->suggested_account_id)->toBe($this->expense->id);

    $draft->forceFill(['suggested_account_id' => $this->expense->id])->save();
    $this->import->forceFill(['status' => BankStatementImportStatus::Ready->value])->save();

    expect(app(ConfirmStatementLineSuggestions::class)->handle($this->import))->toBe(1)
        ->and($draft->fresh()->isDraft())->toBeTrue()
        ->and($other->fresh()->match_status)->toBe(StatementLineMatchStatus::Created);
});

it('is still offered a payment recorded since, and is a draft again when that is not it', function () {
    $line = ($this->line)(-10000, ['drafted_at' => now(), 'suggested_account_id' => $this->expense->id, 'suggested_class_id' => $this->projectA->id, 'memo' => 'Hall']);
    $this->import->forceFill(['status' => BankStatementImportStatus::Committed->value])->save();
    $entry = JournalEntry::create(['entry_no' => 'JE-HAND', 'entry_date' => '2026-06-10', 'memo' => 'Paid by hand']);
    $entry->lines()->createMany([
        ['account_id' => $this->expense->id, 'debit_cents' => 10000, 'credit_cents' => 0, 'line_order' => 0],
        ['account_id' => $this->bank->id, 'debit_cents' => 0, 'credit_cents' => 10000, 'line_order' => 1],
    ]);
    app(JournalPoster::class)->post($entry);

    expect(app(LateMatchFinder::class)->run())->toBe(1)
        ->and($line->fresh()->isPossibleMatch())->toBeTrue()
        ->and($line->fresh()->isDraft())->toBeFalse();

    app(ResolvePossibleMatch::class)->reject($line->fresh());

    expect($line->fresh())->memo->toBe('Hall')->suggested_account_id->toBe($this->expense->id)->suggested_class_id->toBe($this->projectA->id)
        ->and($line->fresh()->isDraft())->toBeTrue();
});

it('comes back to For Review as an ordinary line when its entry is deleted', function () {
    $line = ($this->line)(10000, ['drafted_at' => now(), 'suggested_account_id' => $this->income->id]);
    $entry = app(RecordStatementLine::class)->handle($line, $this->income->id);

    app(TransactionDeleter::class)->delete($entry);

    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched)
        ->and($line->fresh()->isDraft())->toBeFalse();
});

it('stays a draft through being excluded and included again', function () {
    $line = ($this->line)(10000, ['drafted_at' => now(), 'suggested_account_id' => $this->income->id]);

    ($this->review)()->call('exclude', $line->id)->assertDontSee('E-TRANSFER 0042')->set('showExcluded', true)->assertSee('E-TRANSFER 0042')->assertDontSeeHtml('data-test="review-draft"')->call('includeLine', $line->id);

    expect($line->fresh()->isDraft())->toBeTrue();
});

// ---- the import wizard --------------------------------------------------------------

it('leaves a draft in For Review when the statement is imported, and posts the rest', function () {
    $draft = ($this->line)(-10000);
    $added = ($this->line)(20000, ['description' => 'DEPOSIT']);

    $page = ($this->wizard)()
        ->assertSeeHtml('data-test="line-class-'.$draft->id.'"')
        ->set("lineCategory.{$draft->id}", $this->expense->id)
        ->set("lineClass.{$draft->id}", $this->projectA->id)
        ->call('saveLineMemo', $draft->id, 'To ask about')
        ->call('saveDraft', $draft->id)
        ->assertSeeHtml('data-state="draft"')
        ->assertSeeHtml('data-test="import-draft-count"')
        ->set("lineCategory.{$added->id}", $this->income->id)
        ->set("lineClass.{$added->id}", $this->projectB->id)
        ->call('commitImport')
        ->assertRedirect();

    $draft->refresh();
    expect($draft->isDraft())->toBeTrue()
        ->and($draft->suggested_account_id)->toBe($this->expense->id)
        ->and($draft->suggested_class_id)->toBe($this->projectA->id)
        ->and($draft->memo)->toBe('To ask about')
        ->and(JournalEntry::count())->toBe(1)
        ->and(JournalLine::query()->where('account_id', $this->income->id)->value('class_id'))->toBe($this->projectB->id)
        ->and(app(StatementImportCommitter::class)->draftCount($this->import->fresh()))->toBe(1)
        ->and(BankReconciliation::query()->firstOrFail()->markedLineIds())->toBe([(int) $added->fresh()->matched_journal_line_id]);

    ($this->review)()->assertSee('To ask about')->call('accept', $draft->id);
    expect(JournalLine::query()->where('account_id', $this->expense->id)->value('class_id'))->toBe($this->projectA->id);
});

it('keeps a draft a draft while it is changed in the wizard, until it is confirmed', function () {
    $line = ($this->line)(-10000, ['drafted_at' => now()]);

    $page = ($this->wizard)()->set("lineCategory.{$line->id}", $this->expense->id);
    expect($line->fresh()->isDraft())->toBeTrue()->and($line->fresh()->suggested_account_id)->toBe($this->expense->id);

    $page->call('confirmSuggestion', $line->id)->assertSeeHtml('data-state="confirmed"');
    expect($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Created)->and($line->fresh()->drafted_at)->toBeNull();

    // Nothing says what to record: there is nothing to confirm.
    $empty = ($this->line)(-20000, ['drafted_at' => now()]);
    expect(app(ConfirmStatementLineSuggestions::class)->handleLine($empty))->toBeFalse()->and($empty->fresh()->isDraft())->toBeTrue();
});

it('forgets the draft, class and description of a line that is skipped', function () {
    $line = ($this->line)(-10000, ['drafted_at' => now(), 'memo' => 'Mine', 'suggested_class_id' => $this->projectA->id]);

    ($this->wizard)()->call('ignore', $line->id)->assertSet("lineClass.{$line->id}", '')->call('restore', $line->id);

    expect($line->fresh())->memo->toBeNull()->suggested_class_id->toBeNull()->drafted_at->toBeNull()
        ->and($line->fresh()->match_status)->toBe(StatementLineMatchStatus::Unmatched);
});

// ---- permissions ---------------------------------------------------------------------

it('keeps classes, descriptions and drafts to members who may modify banking', function () {
    $line = ($this->line)(-10000);
    $viewer = grantedMember($this->company, [Activity::Banking->value => Grant::partial(PermissionAction::View)]);
    $page = fn () => Livewire::actingAs($viewer)->test('pages::banking.review', ['company' => $this->company])->assertOk();

    $page()->assertDontSeeHtml('data-test="review-save-draft"')->assertDontSeeHtml('data-test="line-description-edit-'.$line->id.'"');
    $page()->call('saveDraft', $line->id)->assertForbidden();
    $page()->call('saveLineMemo', $line->id, 'Mine')->assertForbidden();
    $page()->set("lineClass.{$line->id}", $this->projectA->id)->assertForbidden();

    expect($line->fresh())->memo->toBeNull()->suggested_class_id->toBeNull()->drafted_at->toBeNull();
});

it('lets a member who may only create draft lines of an import in progress, not in For Review', function () {
    $line = ($this->line)(-10000);
    $this->import->forceFill(['status' => BankStatementImportStatus::Ready->value])->save();
    $creator = grantedMember($this->company, [Activity::Banking->value => Grant::partial(PermissionAction::View, PermissionAction::Create)]);

    Livewire::actingAs($creator)->test('pages::banking.import', ['company' => $this->company])->set('account_id', $this->bank->id)
        ->call('saveLineMemo', $line->id, 'Mine')->call('saveDraft', $line->id)->assertOk();
    expect($line->fresh()->isDraft())->toBeTrue()->and($line->fresh()->memo)->toBe('Mine');

    Livewire::actingAs($creator)->test('pages::banking.review', ['company' => $this->company])->call('saveLineMemo', $line->id, 'Changed')->assertForbidden();
    expect($line->fresh()->memo)->toBe('Mine');
});

it('reaches no other organization\'s lines', function () {
    $other = Company::factory()->create(['features_classes' => true]);
    app()->instance('current_company', $other);
    $bank = Account::query()->where('subtype', AccountSubtype::Bank->value)->firstOrFail();
    $theirs = BankStatementLine::factory()->create(['bank_statement_import_id' => BankStatementImport::factory()->create(['account_id' => $bank->id])->id, 'account_id' => $bank->id, 'amount_cents' => 100, 'description' => 'THEIRS']);
    app()->instance('current_company', $this->company);

    ($this->review)()->assertDontSee('THEIRS')->call('saveDraft', $theirs->id)->call('saveLineMemo', $theirs->id, 'Mine');

    expect(BankStatementLine::withoutGlobalScopes()->findOrFail($theirs->id))->memo->toBeNull()->drafted_at->toBeNull();
});
