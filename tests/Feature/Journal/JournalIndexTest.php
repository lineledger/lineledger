<?php

use App\Enums\Activity;
use App\Enums\CompanyRole;
use App\Enums\PermissionAction;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Company;
use App\Models\Contact;
use App\Models\GridPreference;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\User;
use App\Support\Access\Grant;
use App\Support\Reporting\SourceLinkResolver;
use Illuminate\Support\Carbon;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;

beforeEach(function () {
    Carbon::setTestNow('2026-12-15 18:00:00');

    $this->company = Company::factory()->create(['timezone' => 'America/Regina', 'fiscal_year_start_month' => 1]);
    app()->instance('current_company', $this->company);

    $this->owner = User::factory()->create(['name' => 'Olive Owner']);
    $this->dana = User::factory()->create(['name' => 'Dana Reid']);
    $this->company->members()->attach($this->owner, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->owner);

    [$this->bank, $this->rent, $this->fees] = Account::query()->orderBy('code')->take(3)->get()->all();
    $this->contact = Contact::factory()->create(['display_name' => 'Harbour Properties']);
});

afterEach(function () {
    Carbon::setTestNow();
    app()->forgetInstance('current_company');
});

/** A balanced two-line entry, posted by the given user unless told otherwise. */
function journalListEntry(string $no, string $date, array $attributes = [], ?Account $debit = null, int $cents = 10_000): JournalEntry
{
    $entry = JournalEntry::create([
        'entry_no' => $no, 'entry_date' => $date, 'memo' => "Memo {$no}",
        'is_posted' => true, 'posted_at' => $date.' 20:00:00', 'posted_by_user_id' => test()->owner->id,
        ...$attributes,
    ]);
    $entry->lines()->create(['account_id' => ($debit ?? test()->rent)->id, 'contact_id' => test()->contact->id, 'debit_cents' => $cents, 'credit_cents' => 0, 'line_order' => 0, 'memo' => "Line {$no}"]);
    $entry->lines()->create(['account_id' => test()->bank->id, 'debit_cents' => 0, 'credit_cents' => $cents, 'line_order' => 1]);

    return $entry;
}

function journalList(array $query = []): Testable
{
    return Livewire::withQueryParams($query)->test('pages::journal.index', ['company' => test()->company]);
}

/** @return list<string> entry numbers, in the order listed */
function journalListNumbers(Testable $page): array
{
    return $page->instance()->entries->pluck('entry_no')->all();
}

/** @return list<list<string>> heading row first */
function journalListCsv(Testable $page): array
{
    $csv = (string) base64_decode((string) data_get($page->call('exportCsv')->effects, 'download.content'));

    return array_map(fn (string $line): array => str_getcsv($line, escape: ''), array_filter(explode("\n", $csv)));
}

it('lists every date by default, future ones included', function () {
    journalListEntry('JE-OLD', '2019-03-01');
    journalListEntry('JE-FUTURE', '2027-06-30');

    $page = journalList()->assertSet('period', 'all');

    expect(journalListNumbers($page))->toBe(['JE-FUTURE', 'JE-OLD']);
});

it('filters by date range, both ends included, or by one end only', function () {
    foreach (['2026-10-31', '2026-11-01', '2026-11-30', '2026-12-01'] as $date) {
        journalListEntry('JE-'.$date, $date);
    }

    expect(journalListNumbers(journalList(['start' => '2026-11-01', 'end' => '2026-11-30'])))->toBe(['JE-2026-11-30', 'JE-2026-11-01'])
        ->and(journalListNumbers(journalList(['start' => '2026-11-30'])))->toBe(['JE-2026-12-01', 'JE-2026-11-30'])
        ->and(journalListNumbers(journalList(['end' => '2026-11-01'])))->toBe(['JE-2026-11-01', 'JE-2026-10-31']);
});

it('turns a period into dates, and names the period two dates make up', function () {
    $page = journalList()->set('period', 'last_month')
        ->assertSet('startDate', '2026-11-01')->assertSet('endDate', '2026-11-30')->assertSet('period', 'last_month');

    $page->set('startDate', '2026-11-05')->assertSet('period', 'custom');
    $page->set('period', 'all')->assertSet('startDate', '')->assertSet('endDate', '');

    journalList(['start' => '2026-11-01', 'end' => '2026-11-30'])->assertSet('period', 'last_month');
});

it('ignores a date that is not one', function (string $value) {
    journalListEntry('JE-1', '2026-11-01');

    $page = journalList(['start' => $value, 'end' => $value]);

    expect(journalListNumbers($page))->toBe(['JE-1'])->and($page->instance()->activeFilters)->toBe([]);
})->with(['2026-02-31', 'yesterday', '2026-11', "1' or '1"]);

it('filters by account, type, who posted it and status, alone and together', function () {
    journalListEntry('JE-RENT', '2026-11-01');
    journalListEntry('JE-FEES', '2026-11-02', ['posted_by_user_id' => $this->dana->id], $this->fees);
    journalListEntry('JE-BILL', '2026-11-03', ['source_type' => Bill::class, 'source_id' => 1, 'posted_by_user_id' => $this->dana->id]);
    journalListEntry('JE-API', '2026-11-04', ['source_type' => Invoice::class, 'source_id' => 1, 'posted_by_user_id' => null]);
    journalListEntry('JE-DRAFT', '2026-11-05', ['is_posted' => false, 'posted_at' => null, 'posted_by_user_id' => null]);
    $voided = journalListEntry('JE-VOID', '2026-11-06', ['voided_at' => now(), 'voided_by_user_id' => $this->dana->id]);
    journalListEntry('JE-REV', '2026-11-07', ['reverses_entry_id' => $voided->id]);

    $numbers = fn (array $query): array => journalListNumbers(journalList($query));

    expect($numbers(['account' => (string) $this->fees->id]))->toBe(['JE-FEES'])
        ->and($numbers(['type' => 'Bill']))->toBe(['JE-BILL'])
        ->and($numbers(['type' => 'manual']))->toBe(['JE-VOID', 'JE-DRAFT', 'JE-FEES', 'JE-RENT'])
        ->and($numbers(['type' => 'reversal']))->toBe(['JE-REV'])
        ->and($numbers(['type' => 'NotAType']))->toHaveCount(7)
        ->and($numbers(['by' => (string) $this->dana->id]))->toBe(['JE-BILL', 'JE-FEES'])
        // Posted with nobody signed in; a draft hasn't been posted at all.
        ->and($numbers(['by' => 'none']))->toBe(['JE-API'])
        ->and($numbers(['status' => 'draft']))->toBe(['JE-DRAFT'])
        ->and($numbers(['status' => 'voided']))->toBe(['JE-VOID'])
        ->and($numbers(['by' => (string) $this->dana->id, 'type' => 'Bill', 'start' => '2026-11-03', 'q' => 'JE-B']))->toBe(['JE-BILL'])
        ->and($numbers(['by' => (string) $this->dana->id, 'status' => 'draft']))->toBe([]);

    expect(journalList()->instance()->postedByOptions)->toBe([$this->dana->id => 'Dana Reid', $this->owner->id => 'Olive Owner', 'none' => 'No user recorded']);
});

it('shows each filter in use and removes one or all of them', function () {
    journalListEntry('JE-1', '2026-11-01');

    $page = journalList(['start' => '2026-11-01', 'by' => (string) $this->owner->id, 'q' => 'JE-1'])
        ->assertSeeHtml('data-test="journal-filter-dates"')->assertSee('Posted by: Olive Owner')->assertSee('From 2026-11-01');

    $page->call('clearFilter', 'posted_by')->assertSet('postedBy', '')->assertSet('startDate', '2026-11-01');
    $page->call('clearFilters')->assertSet('startDate', '')->assertSet('search', '')->assertSet('period', 'all')
        ->assertDontSeeHtml('data-test="journal-clear-filters"');
});

it('sorts by date, entry number and posting time, and ignores any other column', function () {
    journalListEntry('JE-B', '2026-11-01', ['posted_at' => '2026-11-09 10:00:00']);
    journalListEntry('JE-A', '2026-11-02', ['posted_at' => '2026-11-03 10:00:00']);

    $page = journalList();
    expect(journalListNumbers($page))->toBe(['JE-A', 'JE-B']);
    expect(journalListNumbers($page->call('sortBy', 'date')))->toBe(['JE-B', 'JE-A']);
    expect(journalListNumbers($page->call('sortBy', 'entry')))->toBe(['JE-B', 'JE-A']);
    expect(journalListNumbers($page->call('sortBy', 'posted')))->toBe(['JE-B', 'JE-A']);
    expect(journalListNumbers($page->call('sortBy', 'memo')->assertSet('sortField', 'posted')))->toBe(['JE-B', 'JE-A']);
    expect(journalListNumbers(journalList(['sort' => 'company_id; --', 'dir' => 'sideways'])))->toBe(['JE-A', 'JE-B']);
});

it('returns to the first page when a filter changes, and clamps the page size', function () {
    foreach (range(1, 30) as $i) {
        journalListEntry(sprintf('JE-%03d', $i), '2026-11-01');
    }

    $page = journalList()->call('gotoPage', 2);
    expect(journalListNumbers($page))->toHaveCount(5);
    expect(journalListNumbers($page->set('search', 'JE-0')))->toHaveCount(25);
    expect(journalListNumbers(journalList(['per' => '100000'])))->toHaveCount(25)
        ->and(journalListNumbers(journalList(['per' => '50'])))->toHaveCount(30);
});

it('remembers the chosen columns per user and organization', function () {
    journalListEntry('JE-1', '2026-11-01', ['posted_at' => '2026-11-02 04:30:00']);

    journalList()->assertSet('visibleColumns', ['type', 'memo', 'posted_by', 'status'])
        ->assertSee('Manual entry')->assertDontSee('Harbour Properties')
        ->set('visibleColumns', ['posted_on', 'name', 'made_up'])
        ->assertSet('visibleColumns', ['name', 'posted_on'])
        ->assertSee('Harbour Properties')
        // On the organization's clock, not UTC.
        ->assertSee('2026-11-01 22:30')->assertDontSee('Manual entry</td>', false);

    journalList()->assertSet('visibleColumns', ['name', 'posted_on']);
    expect(GridPreference::withoutGlobalScopes()->where('grid_key', 'journal_entries')->count())->toBe(1);

    $this->company->members()->attach($this->dana, ['role' => CompanyRole::Owner->value]);
    $this->actingAs($this->dana);
    journalList()->assertSet('visibleColumns', ['type', 'memo', 'posted_by', 'status']);
});

it('lists each entry’s accounts with debits and credits when lines are on', function () {
    journalListEntry('JE-1', '2026-11-01', cents: 123_456);

    journalList()->assertDontSeeHtml('data-test="journal-line"')
        ->set('showLines', true)
        ->assertSeeHtml('data-test="journal-line"')->assertSee($this->rent->displayName())->assertSee('Line JE-1')->assertSee('1,234.56');
});

it('never lists another organization’s entries, people or accounts', function () {
    journalListEntry('JE-MINE', '2026-11-01');

    $other = Company::factory()->create();
    $stranger = User::factory()->create(['name' => 'Sam Stranger']);
    app()->instance('current_company', $other);
    $account = Account::query()->orderBy('code')->firstOrFail();
    $entry = JournalEntry::create(['entry_no' => 'JE-THEIRS', 'entry_date' => '2026-11-01', 'is_posted' => true, 'posted_by_user_id' => $stranger->id, 'source_type' => Bill::class]);
    $entry->lines()->create(['account_id' => $account->id, 'debit_cents' => 100, 'credit_cents' => 0]);
    app()->instance('current_company', $this->company);

    $page = journalList()->assertDontSee('JE-THEIRS')->assertDontSee('Sam Stranger');
    expect($page->instance()->typeOptions)->not->toHaveKey('Bill');

    expect(journalListNumbers(journalList(['account' => (string) $account->id])))->toBe([])
        ->and(journalListNumbers(journalList(['by' => (string) $stranger->id])))->toBe([]);
    expect(journalList(['by' => (string) $stranger->id])->html())->not->toContain('Sam Stranger');
});

it('downloads every matching entry with every column, one row per entry', function () {
    foreach (range(1, 30) as $i) {
        journalListEntry(sprintf('JE-%03d', $i), '2026-11-01');
    }
    journalListEntry('JE-OTHER', '2026-12-01');

    $rows = journalListCsv(journalList(['start' => '2026-11-01', 'end' => '2026-11-30'])->set('visibleColumns', []));

    expect($rows)->toHaveCount(31)
        ->and($rows[0])->toBe(['Date', 'Entry #', 'Type', 'Name', 'Accounts', 'Memo', 'Amount', 'Posted by', 'Posted on', 'Voided by', 'Voided on', 'Status'])
        ->and($rows[1])->toBe(['2026-11-01', 'JE-030', 'Manual entry', 'Harbour Properties', $this->rent->displayName().', '.$this->bank->displayName(), 'Memo JE-030', '100.00', 'Olive Owner', '2026-11-01 14:00', '', '', 'Posted']);
});

it('shortens several names on the page but downloads them all', function () {
    $entry = journalListEntry('JE-1', '2026-11-01');
    $second = Contact::factory()->create(['display_name' => 'Westcoast Heating']);
    $entry->lines()->where('line_order', 1)->firstOrFail()->update(['contact_id' => $second->id]);

    $page = journalList()->set('visibleColumns', ['name'])->assertSee('Harbour Properties +1')->assertDontSee('Westcoast Heating');

    expect(journalListCsv($page)[1][3])->toBe('Harbour Properties, Westcoast Heating');
});

it('downloads one row per line when lines are on, and the same list as Excel', function () {
    journalListEntry('JE-1', '2026-11-01');

    $page = journalList()->set('showLines', true);
    $rows = journalListCsv($page);

    expect($rows)->toHaveCount(3)
        ->and(array_slice($rows[1], 0, 10))->toBe(['2026-11-01', 'JE-1', 'Manual entry', $this->rent->code, $this->rent->displayName(), 'Harbour Properties', 'Memo JE-1', 'Line JE-1', '100.00', '0.00'])
        ->and(array_slice($rows[2], 8, 2))->toBe(['0.00', '100.00']);

    $page->call('exportXlsx')->assertFileDownloaded('journal-entries-2026-12-15.xlsx');
    journalList(['start' => '2026-11-01', 'end' => '2026-11-30'])->call('exportXlsx')
        ->assertFileDownloaded('journal-entries-2026-11-01-to-2026-11-30.xlsx');
});

it('offers and allows a download only to a member who may print the journal', function () {
    $viewer = grantedMember($this->company, [Activity::Journal->value => Grant::partial(PermissionAction::View)]);

    $this->actingAs($viewer);
    Livewire::test('pages::journal.index', ['company' => $this->company])
        ->assertDontSeeHtml('data-test="journal-download"')
        ->call('exportCsv')->assertForbidden();
});

it('names every kind of entry the app posts', function () {
    $written = [];

    foreach ((new Finder)->files()->in([app_path('Services'), app_path('Actions')])->name('*.php') as $file) {
        preg_match_all("/JournalEntry::(?:query\(\)->)?create\(\[(?:(?!\]\)).)*?'source_type' => (\w+)::class/s", $file->getContents(), $matches);
        array_push($written, ...$matches[1]);
    }

    expect(count($written))->toBeGreaterThan(10);

    $resolver = (string) file_get_contents(app_path('Support/Reporting/SourceLinkResolver.php'));
    foreach (array_unique($written) as $class) {
        expect($resolver)->toContain("{$class}::class => __(");
    }

    expect(SourceLinkResolver::typeLabel('App\\Models\\SomethingNew'))->toBe('Something New')
        ->and(SourceLinkResolver::typeLabel('qbd_import'))->toBe('QuickBooks import');
});
