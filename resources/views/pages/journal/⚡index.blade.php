<?php

use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\RemembersGridColumns;
use App\Models\Account;
use App\Models\Company;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\User;
use App\Services\Reporting\CsvExporter;
use App\Services\Reporting\XlsxExporter;
use App\Support\Access\CurrentViewer;
use App\Support\Access\PayrollDetail;
use App\Support\Access\PermissionSet;
use App\Support\Reporting\ReportDatePresets;
use App\Support\Reporting\SourceLinkResolver;
use App\Support\Search\DocumentSearchFields;
use App\Support\Search\SearchFields;
use App\Support\Search\SearchTerms;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Journal')] class extends Component {
    use RemembersGridColumns;
    use WithPagination;

    /** Selectable page sizes; a download always covers every matching entry. */
    public const PAGE_SIZES = [25, 50, 100, 250];

    /** Optional columns, in display order. Date, Entry # and Amount always show. */
    private const GRID_COLUMNS = ['type', 'name', 'accounts', 'memo', 'posted_by', 'posted_on', 'voided_by', 'voided_on', 'status'];

    /** Sortable columns: the key in the URL => the database column. */
    private const SORTS = ['date' => 'entry_date', 'entry' => 'entry_no', 'posted' => 'posted_at'];

    /** Type filter values that aren't a source document. */
    private const TYPE_MANUAL = 'manual';
    private const TYPE_REVERSAL = 'reversal';

    /** "Posted by" filter value for entries posted with nobody signed in. */
    private const POSTED_BY_NOBODY = 'none';

    public Company $company;

    #[Url(as: 'status')]
    public string $statusFilter = 'all';

    #[Url(as: 'q')]
    public string $search = '';

    /** Blank means no limit on that side, so every entry shows until a date is picked. */
    #[Url(as: 'start')]
    public string $startDate = '';

    #[Url(as: 'end')]
    public string $endDate = '';

    /** The Period picker: a ReportDatePresets key, always derived from the two dates on load. */
    public string $period = 'all';

    #[Url(as: 'account')]
    public string $accountId = '';

    #[Url(as: 'type')]
    public string $type = '';

    #[Url(as: 'by')]
    public string $postedBy = '';

    #[Url(as: 'lines')]
    public bool $showLines = false;

    #[Url(as: 'sort')]
    public string $sortField = 'date';

    #[Url(as: 'dir')]
    public string $sortDirection = 'desc';

    #[Url(as: 'per')]
    public int $perPage = 25;

    /** The viewer's permissions, resolved once per request (not Livewire state). */
    private ?PermissionSet $viewerPermissions = null;

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->restoreGridColumns();
        $this->period = $this->periodForDates();
    }

    protected function gridKey(): string
    {
        return 'journal_entries';
    }

    protected function gridColumns(): array
    {
        return self::GRID_COLUMNS;
    }

    protected function defaultGridColumns(): array
    {
        return ['type', 'memo', 'posted_by', 'status'];
    }

    /** @return array<string, string> */
    public function columnLabels(): array
    {
        return [
            'type' => __('Type'),
            'name' => __('Name'),
            'accounts' => __('Accounts'),
            'memo' => __('Memo'),
            'posted_by' => __('Posted by'),
            'posted_on' => __('Posted on'),
            'voided_by' => __('Voided by'),
            'voided_on' => __('Voided on'),
            'status' => __('Status'),
        ];
    }

    public function showsColumn(string $key): bool
    {
        return in_array($key, $this->visibleColumns, true);
    }

    /**
     * The chosen columns left of the amount, in display order. Status sits to
     * the right of it.
     *
     * @return list<string>
     */
    public function leadingColumns(): array
    {
        return array_values(array_diff(array_intersect(self::GRID_COLUMNS, $this->visibleColumns), ['status']));
    }

    /** Any change to what is listed returns to the first page. */
    public function updated(string $property): void
    {
        if (in_array($property, ['statusFilter', 'search', 'startDate', 'endDate', 'period', 'accountId', 'type', 'postedBy', 'perPage'], true)) {
            $this->resetPage();
        }
    }

    public function updatedPeriod(): void
    {
        if ($this->period === 'custom') {
            return;
        }

        [$this->startDate, $this->endDate] = $this->presetDates($this->period) ?? ['', ''];
        $this->period = $this->periodForDates();
    }

    public function updatedStartDate(): void
    {
        $this->period = $this->periodForDates();
    }

    public function updatedEndDate(): void
    {
        $this->period = $this->periodForDates();
    }

    /** @return array<string, string> */
    public function periodOptions(): array
    {
        $presets = array_diff_key(ReportDatePresets::options(), ['all' => true, 'custom' => true]);

        return ['all' => __('All dates'), ...array_map(fn (string $label): string => __($label), $presets), 'custom' => __('Custom')];
    }

    /**
     * A preset's dates; null for "all", "custom" and anything unknown. The
     * presets' own "All" ends today, which would hide future-dated entries.
     *
     * @return array{0: string, 1: string}|null
     */
    private function presetDates(string $key): ?array
    {
        $range = $key === 'all' ? null : ReportDatePresets::resolve(
            $key,
            (int) ($this->company->fiscal_year_start_month ?: 1),
            $this->company->currentDateTime(),
        );

        return $range === null ? null : [$range[0]->toDateString(), $range[1]->toDateString()];
    }

    /** The preset the two dates make up, so a bookmarked range is never mislabelled. */
    private function periodForDates(): string
    {
        if ($this->startDate === '' && $this->endDate === '') {
            return 'all';
        }

        foreach (array_keys(ReportDatePresets::options()) as $key) {
            if ($this->presetDates($key) === [$this->startDate, $this->endDate]) {
                return $key;
            }
        }

        return 'custom';
    }

    public function sortBy(string $field): void
    {
        if (! array_key_exists($field, self::SORTS)) {
            return;
        }

        $this->sortDirection = $this->sortField === $field && $this->sortDirection === 'desc' ? 'asc' : 'desc';
        $this->sortField = $field;
        $this->resetPage();
    }

    public function clearFilter(string $filter): void
    {
        match ($filter) {
            'dates' => $this->reset('startDate', 'endDate', 'period'),
            'search' => $this->reset('search'),
            'account' => $this->reset('accountId'),
            'type' => $this->reset('type'),
            'posted_by' => $this->reset('postedBy'),
            'status' => $this->reset('statusFilter'),
            default => null,
        };

        $this->resetPage();
    }

    public function clearFilters(): void
    {
        $this->reset('startDate', 'endDate', 'period', 'search', 'accountId', 'type', 'postedBy', 'statusFilter');
        $this->resetPage();
    }

    /**
     * The filters in effect, for the removable chips and the Excel heading.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function activeFilters(): array
    {
        $start = $this->dateFilter($this->startDate)?->toDateString();
        $end = $this->dateFilter($this->endDate)?->toDateString();
        $dates = match (true) {
            $start !== null && $end !== null => __(':start to :end', ['start' => $start, 'end' => $end]),
            $start !== null => __('From :date', ['date' => $start]),
            $end !== null => __('Until :date', ['date' => $end]),
            default => null,
        };

        $account = $this->accountId === '' ? null : $this->accountOptions->firstWhere('id', (int) $this->accountId);
        $status = $this->statusOptions()[$this->statusFilter] ?? null;

        return array_filter([
            'dates' => $dates,
            'search' => trim($this->search) === '' ? null : __('Search').': '.trim($this->search),
            'account' => $this->accountId === '' ? null : __('Account').': '.($account ? trim($account->code.' '.$account->displayName()) : '—'),
            'type' => $this->typeFilter() === null ? null : __('Type').': '.$this->typeOptions[$this->typeFilter()],
            'posted_by' => $this->postedBy === '' ? null : __('Posted by').': '.($this->postedByOptions[$this->postedBy] ?? '—'),
            'status' => $this->statusFilter === 'all' || $status === null ? null : __('Status').': '.$status,
        ]);
    }

    /** @return array<string, string> */
    public function statusOptions(): array
    {
        return ['all' => __('All'), 'draft' => __('Drafts'), 'posted' => __('Posted'), 'voided' => __('Voided')];
    }

    #[Computed]
    public function accountOptions()
    {
        return Account::query()->orderBy('code')->get(['id', 'code', 'name']);
    }

    /**
     * Type filter key => stored source type, for the document types this
     * organization has entries from. A viewer who can't open pay runs isn't
     * offered the payroll ones.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function sourceTypes(): array
    {
        return JournalEntry::query()
            ->whereNotNull('source_type')
            ->distinct()
            ->pluck('source_type')
            ->reject(fn (string $type): bool => PayrollDetail::hides($type, $this->viewer()))
            ->mapWithKeys(fn (string $type): array => [class_basename($type) => $type])
            ->all();
    }

    /** @return array<string, string> */
    #[Computed]
    public function typeOptions(): array
    {
        return collect($this->sourceTypes)
            ->map(fn (string $type): string => SourceLinkResolver::typeLabel($type))
            ->put(self::TYPE_MANUAL, SourceLinkResolver::typeLabel(null))
            ->put(self::TYPE_REVERSAL, SourceLinkResolver::typeLabel(null, reverses: true))
            ->sort()
            ->all();
    }

    /** The type filter in effect; null for none, or for one that isn't offered. */
    private function typeFilter(): ?string
    {
        return array_key_exists($this->type, $this->typeOptions) ? $this->type : null;
    }

    /**
     * Everyone who has posted an entry here, former members included.
     *
     * @return array<int|string, string>
     */
    #[Computed]
    public function postedByOptions(): array
    {
        return User::query()
            ->whereIn('id', JournalEntry::query()->whereNotNull('posted_by_user_id')->select('posted_by_user_id'))
            ->orderBy('name')
            ->pluck('name', 'id')
            ->put(self::POSTED_BY_NOBODY, __('No user recorded'))
            ->all();
    }

    /** A date from the URL or the picker; null when blank or not a real date. */
    private function dateFilter(string $value): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return CarbonImmutable::parse($value);
    }

    /**
     * Every entry matching the filters, sorted: the list and both downloads
     * read this one query.
     *
     * @return Builder<JournalEntry>
     */
    private function filteredQuery(bool $withLines): Builder
    {
        $start = $this->dateFilter($this->startDate);
        $end = $this->dateFilter($this->endDate);
        $type = $this->typeFilter();
        $column = self::SORTS[$this->sortField] ?? 'entry_date';
        $direction = $this->sortDirection === 'asc' ? 'asc' : 'desc';

        return JournalEntry::query()
            ->with(['postedBy:id,name', 'voidedBy:id,name'])
            ->when($withLines, fn ($q) => $q->with(['lines.account', 'lines.contact']))
            ->withSum('lines as total_debits_cents', 'debit_cents')
            ->when($this->statusFilter === 'draft', fn ($q) => $q->where('is_posted', false))
            ->when($this->statusFilter === 'posted', fn ($q) => $q->where('is_posted', true)->whereNull('voided_at'))
            ->when($this->statusFilter === 'voided', fn ($q) => $q->whereNotNull('voided_at'))
            ->when($start !== null, fn ($q) => $q->where('entry_date', '>=', $start->toDateString()))
            // Before the next day, so a value stored with a time still counts (SQLite compares text).
            ->when($end !== null, fn ($q) => $q->where('entry_date', '<', $end->addDay()->toDateString()))
            ->when($this->accountId !== '', fn ($q) => $q->whereHas('lines', fn ($l) => $l->where('account_id', (int) $this->accountId)))
            // Which accounts a payroll entry touches, and that it voids a pay run, is payroll detail, as its memo is.
            ->when(($this->accountId !== '' || $type === self::TYPE_REVERSAL) && ! $this->viewer()->seesPayrollDetail(), fn ($q) => PayrollDetail::withoutPayroll($q))
            ->when($type === self::TYPE_MANUAL, fn ($q) => $q->whereNull('source_type')->whereNull('reverses_entry_id'))
            ->when($type === self::TYPE_REVERSAL, fn ($q) => $q->whereNull('source_type')->whereNotNull('reverses_entry_id'))
            ->when(isset($this->sourceTypes[$type ?? '']), fn ($q) => $q->where('source_type', $this->sourceTypes[$type]))
            ->when($this->postedBy === self::POSTED_BY_NOBODY, fn ($q) => $q->where('is_posted', true)->whereNull('posted_by_user_id'))
            ->when(! in_array($this->postedBy, ['', self::POSTED_BY_NOBODY], true), fn ($q) => $q->where('posted_by_user_id', (int) $this->postedBy))
            ->tap(fn ($q) => SearchTerms::parse($this->search)->apply($q, $this->searchFields()))
            ->orderBy($column, $direction)
            ->orderBy('id', $direction);
    }

    #[Computed]
    public function entries()
    {
        $withLines = $this->showLines || $this->showsColumn('name') || $this->showsColumn('accounts');

        return $this->filteredQuery($withLines)
            ->paginate(in_array($this->perPage, self::PAGE_SIZES, true) ? $this->perPage : 25);
    }

    /**
     * What the search looks at. The entry number is always searchable; a memo
     * the viewer can't read can't be searched either (a payroll memo names
     * the employee), nor its lines or amounts.
     */
    private function searchFields(): SearchFields
    {
        $fields = DocumentSearchFields::journalEntries();

        return $this->viewer()->seesPayrollDetail()
            ? $fields
            : $fields->withDetailScope(fn ($q) => PayrollDetail::withoutPayroll($q));
    }

    private function viewer(): PermissionSet
    {
        return $this->viewerPermissions ??= CurrentViewer::permissions($this->company);
    }

    /**
     * Whether the entry's payroll detail is withheld from this viewer
     * (PayrollDetail): its type, name and memo read "Payroll", its accounts
     * and lines aren't listed, and it isn't linked, since the entry page
     * refuses them. Its amount stays.
     */
    public function hidesEntry(JournalEntry $entry): bool
    {
        return PayrollDetail::hidesEntry($entry, $this->viewer());
    }

    /** The entry's memo as this viewer may see it. */
    public function entryMemo(JournalEntry $entry): ?string
    {
        return $this->hidesEntry($entry) ? PayrollDetail::label() : $entry->memo;
    }

    public function entryType(JournalEntry $entry): string
    {
        return $this->hidesEntry($entry)
            ? PayrollDetail::label()
            : SourceLinkResolver::typeLabel($entry->source_type, $entry->reverses_entry_id !== null);
    }

    /** The page of the document that created the entry; null when it has none to open. */
    public function sourceUrl(JournalEntry $entry): ?string
    {
        return $entry->source_type === null || $this->hidesEntry($entry)
            ? null
            : app(SourceLinkResolver::class)->urlFor($entry, $this->company);
    }

    /** Whose entry it is: the contact on its lines, and how many others. */
    public function entryName(JournalEntry $entry): ?string
    {
        return $this->hidesEntry($entry)
            ? PayrollDetail::label()
            : $this->firstAndMore($entry->lines->map(fn (JournalLine $line) => $line->contact?->display_name), 1);
    }

    public function entryAccounts(JournalEntry $entry): ?string
    {
        return $this->hidesEntry($entry)
            ? null
            : $this->firstAndMore($entry->lines->map(fn (JournalLine $line) => $line->account?->displayName()), 2);
    }

    /** @param  \Illuminate\Support\Collection<int, ?string>  $names */
    private function firstAndMore(\Illuminate\Support\Collection $names, int $show): ?string
    {
        $names = $names->filter()->unique()->values();

        return $names->isEmpty()
            ? null
            : $names->take($show)->implode(', ').($names->count() > $show ? ' +'.($names->count() - $show) : '');
    }

    /** A stored UTC time on the organization's clock. */
    public function localTime(?CarbonInterface $at): ?string
    {
        return $at?->copy()->setTimezone($this->company->timezone ?: 'UTC')->format('Y-m-d H:i');
    }

    public function entryStatus(JournalEntry $entry): string
    {
        return match (true) {
            $entry->isVoided() => __('Voided'),
            $entry->isPosted() => __('Posted'),
            default => __('Draft'),
        };
    }

    /** One optional cell's text as this viewer may see it (status and type have their own markup). */
    public function cell(JournalEntry $entry, string $column): ?string
    {
        return match ($column) {
            'type' => $this->entryType($entry),
            'name' => $this->entryName($entry),
            'accounts' => $this->entryAccounts($entry),
            'memo' => $this->entryMemo($entry),
            'posted_by' => $entry->postedBy?->name,
            'posted_on' => $this->localTime($entry->posted_at),
            'voided_by' => $entry->voidedBy?->name,
            'voided_on' => $this->localTime($entry->voided_at),
            'status' => $this->entryStatus($entry),
            default => null,
        };
    }

    /**
     * Headings and rows of a download: every matching entry with every column,
     * whatever the Columns menu shows. With lines on, one row per line; an
     * entry whose payroll detail is withheld stays one row with its total.
     *
     * @return array{headers: list<string>, rows: \Generator<int, list<string|int|null>>, money: list<int>}
     */
    private function export(): array
    {
        $labels = $this->columnLabels();
        $audit = ['posted_by', 'posted_on', 'voided_by', 'voided_on', 'status'];
        $auditLabels = array_map(fn (string $key): string => $labels[$key], $audit);
        $auditCells = fn (JournalEntry $entry): array => array_map(fn (string $key): ?string => $this->cell($entry, $key), $audit);

        if (! $this->showLines) {
            return [
                'headers' => [__('Date'), __('Entry #'), $labels['type'], $labels['name'], $labels['accounts'], $labels['memo'], __('Amount'), ...$auditLabels],
                'rows' => (function () use ($auditCells) {
                    foreach ($this->filteredQuery(withLines: true)->lazy(500) as $entry) {
                        yield [
                            $entry->entry_date->toDateString(), $entry->entry_no, $this->entryType($entry),
                            // In full, where the page shortens them to "+2".
                            $this->hidesEntry($entry) ? PayrollDetail::label() : $entry->lines->map(fn (JournalLine $line) => $line->contact?->display_name)->filter()->unique()->implode(', '),
                            $this->hidesEntry($entry) ? null : $entry->lines->map(fn (JournalLine $line) => $line->account?->displayName())->filter()->unique()->implode(', '),
                            $this->entryMemo($entry), $entry->totalDebitsCents(), ...$auditCells($entry),
                        ];
                    }
                })(),
                'money' => [7],
            ];
        }

        return [
            'headers' => [__('Date'), __('Entry #'), $labels['type'], __('Code'), __('Account'), $labels['name'], $labels['memo'], __('Line memo'), __('Debit'), __('Credit'), ...$auditLabels],
            'rows' => (function () use ($auditCells) {
                foreach ($this->filteredQuery(withLines: true)->lazy(500) as $entry) {
                    $head = [$entry->entry_date->toDateString(), $entry->entry_no, $this->entryType($entry)];

                    if ($this->hidesEntry($entry)) {
                        yield [...$head, null, null, $this->entryName($entry), $this->entryMemo($entry), null, $entry->totalDebitsCents(), $entry->totalCreditsCents(), ...$auditCells($entry)];

                        continue;
                    }

                    foreach ($entry->lines as $line) {
                        yield [
                            ...$head, $line->account?->code, $line->account?->displayName(), $line->contact?->display_name,
                            $entry->memo, $line->memo, (int) $line->debit_cents, (int) $line->credit_cents, ...$auditCells($entry),
                        ];
                    }
                }
            })(),
            'money' => [9, 10],
        ];
    }

    private function exportFilename(string $extension): string
    {
        $start = $this->dateFilter($this->startDate)?->toDateString();
        $end = $this->dateFilter($this->endDate)?->toDateString() ?? $this->company->currentDateTime()->toDateString();

        return 'journal-entries-'.($start === null ? '' : $start.'-to-').$end.'.'.$extension;
    }

    #[Requires(null, PermissionAction::Print)]
    public function exportCsv()
    {
        $export = $this->export();

        $rows = (function () use ($export) {
            foreach ($export['rows'] as $row) {
                foreach ($export['money'] as $column) {
                    $row[$column - 1] = CsvExporter::cents((int) $row[$column - 1]);
                }

                yield $row;
            }
        })();

        return app(CsvExporter::class)->stream($this->exportFilename('csv'), $export['headers'], $rows);
    }

    #[Requires(null, PermissionAction::Print)]
    public function exportXlsx()
    {
        $export = $this->export();

        return app(XlsxExporter::class)->listTable(
            $this->exportFilename('xlsx'),
            __('Journal'),
            __('Journal Entries'),
            $this->company,
            $this->activeFilters === [] ? [__('All dates')] : array_values($this->activeFilters),
            $export['headers'],
            $export['rows'],
            moneyColumns: $export['money'],
            columnWidths: $this->showLines
                ? [1 => 12, 2 => 16, 3 => 18, 4 => 10, 5 => 32, 6 => 26, 7 => 40, 8 => 40, 9 => 14, 10 => 14, 11 => 22, 12 => 17, 13 => 22, 14 => 17, 15 => 10]
                : [1 => 12, 2 => 16, 3 => 18, 4 => 26, 5 => 40, 6 => 40, 7 => 14, 8 => 22, 9 => 17, 10 => 22, 11 => 17, 12 => 10],
        );
    }
}; ?>

<section class="w-full">
    <div class="mb-6 flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div>
            <flux:heading size="xl" level="1">{{ __('Journal Entries') }}</flux:heading>
            <flux:subheading>{{ __('All postings to the general ledger.') }}</flux:subheading>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <flux:dropdown align="end">
                <flux:button variant="ghost" icon="view-columns" icon:trailing="chevron-down" data-test="journal-columns">{{ __('Columns') }}</flux:button>
                <flux:menu>
                    <flux:menu.checkbox.group wire:model.live="visibleColumns">
                        @foreach ($this->columnLabels() as $key => $label)
                            <flux:menu.checkbox value="{{ $key }}" keep-open data-test="journal-column-{{ $key }}">{{ $label }}</flux:menu.checkbox>
                        @endforeach
                    </flux:menu.checkbox.group>
                </flux:menu>
            </flux:dropdown>
            @callable($this, 'exportCsv')
                <flux:dropdown align="end">
                    <flux:button icon="arrow-down-tray" icon:trailing="chevron-down" data-test="journal-download">{{ __('Download') }}</flux:button>
                    <flux:menu>
                        <flux:menu.item icon="document-text" wire:click="exportCsv" data-test="journal-export-csv">{{ __('CSV') }}</flux:menu.item>
                        <flux:menu.item icon="table-cells" wire:click="exportXlsx" data-test="journal-export-xlsx">{{ __('Excel') }}</flux:menu.item>
                    </flux:menu>
                </flux:dropdown>
            @endcallable
            <flux:button variant="primary" icon="plus" :href="route('journal.create', ['company' => $company->slug])" wire:navigate data-test="new-journal-button">
                {{ __('New entry') }}
            </flux:button>
        </div>
    </div>

    <div class="mb-3 grid grid-cols-2 gap-3 lg:grid-cols-12">
        <div class="col-span-2 lg:col-span-6">
            <flux:input wire:model.live.debounce.300ms="search" :label="__('Search')" placeholder="{{ __('Entry no, memo, amount or date…') }}" icon="magnifying-glass" data-test="journal-search" />
        </div>
        <div class="col-span-2">
            <flux:select wire:model.live="period" :label="__('Period')" data-test="journal-period">
                @foreach ($this->periodOptions() as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
        <div class="min-w-0 lg:col-span-2 [&_[data-flux-field]]:grid-cols-[minmax(0,1fr)]">
            <flux:input type="date" wire:model.live="startDate" :label="__('Start')" data-test="journal-start" />
        </div>
        <div class="min-w-0 lg:col-span-2 [&_[data-flux-field]]:grid-cols-[minmax(0,1fr)]">
            <flux:input type="date" wire:model.live="endDate" :label="__('End')" data-test="journal-end" />
        </div>
        <div class="lg:col-span-3">
            <flux:select wire:model.live="accountId" :label="__('Account')" data-test="journal-account">
                <flux:select.option value="">{{ __('All accounts') }}</flux:select.option>
                @foreach ($this->accountOptions as $option)
                    <flux:select.option value="{{ $option->id }}">{{ $option->code }} — {{ $option->displayName() }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
        <div class="lg:col-span-3">
            <flux:select wire:model.live="type" :label="__('Type')" data-test="journal-type">
                <flux:select.option value="">{{ __('All types') }}</flux:select.option>
                @foreach ($this->typeOptions as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
        <div class="lg:col-span-3">
            <flux:select wire:model.live="postedBy" :label="__('Posted by')" data-test="journal-posted-by">
                <flux:select.option value="">{{ __('Anyone') }}</flux:select.option>
                @foreach ($this->postedByOptions as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
        <div class="lg:col-span-3">
            <flux:select wire:model.live="statusFilter" :label="__('Status')" data-test="journal-status">
                @foreach ($this->statusOptions() as $value => $label)
                    <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>
    </div>

    <div class="mb-3 flex min-h-10 flex-wrap items-center gap-2">
        @foreach ($this->activeFilters as $key => $label)
            <button
                type="button"
                wire:key="filter-{{ $key }}"
                wire:click="clearFilter('{{ $key }}')"
                class="inline-flex max-w-full items-center gap-1.5 rounded-full bg-muted px-3 py-1 text-sm hover:bg-secondary"
                aria-label="{{ __('Remove filter: :filter', ['filter' => $label]) }}"
                data-test="journal-filter-{{ $key }}"
            >
                <span class="truncate">{{ $label }}</span>
                <flux:icon.x-mark variant="micro" />
            </button>
        @endforeach
        @if ($this->activeFilters !== [])
            <flux:button variant="ghost" size="sm" wire:click="clearFilters" data-test="journal-clear-filters">{{ __('Clear all') }}</flux:button>
        @endif
        <div class="ms-auto">
            <flux:switch wire:model.live="showLines" :label="__('Show lines')" data-test="journal-show-lines" />
        </div>
    </div>

    {{-- Mobile: stacked cards --}}
    <div class="space-y-3 lg:hidden">
        @forelse ($this->entries as $entry)
            {{-- Without an href the card is plain text: the entry page would refuse them. --}}
            <a @if (! $this->hidesEntry($entry)) href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $entry->id]) }}" wire:navigate @endif class="block rounded-lg border border-border p-4" wire:key="journal-card-{{ $entry->id }}" data-test="journal-card">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-mono font-medium">{{ $entry->entry_no }}</span>
                    <flux:badge :color="$entry->isVoided() ? 'zinc' : ($entry->isPosted() ? 'green' : 'amber')" size="sm">{{ $this->entryStatus($entry) }}</flux:badge>
                </div>
                <div class="mt-1 truncate text-sm text-muted-foreground">{{ $this->entryMemo($entry) }}</div>
                <div class="mt-3 flex items-end justify-between gap-2">
                    <div class="text-xs text-muted-foreground">{{ collect([$entry->entry_date->toDateString(), $this->entryType($entry), $entry->postedBy?->name])->filter()->implode(' · ') }}</div>
                    <div class="text-right font-mono font-semibold">{{ number_format((int) $entry->total_debits_cents / 100, 2) }}</div>
                </div>
                @if ($showLines && ! $this->hidesEntry($entry))
                    <div class="mt-3 space-y-1 border-t border-border pt-2 text-sm text-muted-foreground">
                        @foreach ($entry->lines as $line)
                            <div class="flex justify-between gap-3">
                                <span class="min-w-0 truncate">{{ $line->account?->code }} {{ $line->account?->displayName() }}</span>
                                <span class="whitespace-nowrap font-mono">{{ $line->debit_cents ? number_format($line->debit_cents / 100, 2).' '.__('Dr') : number_format($line->credit_cents / 100, 2).' '.__('Cr') }}</span>
                            </div>
                        @endforeach
                    </div>
                @endif
            </a>
        @empty
            <flux:text class="block py-8 text-center text-muted-foreground">{{ $this->activeFilters === [] ? __('No entries yet.') : __('No entries match these filters.') }}</flux:text>
        @endforelse
    </div>

    <div class="hidden overflow-x-auto rounded-lg border border-border lg:block">
        <table class="w-full text-sm">
            <thead class="bg-muted">
                <tr>
                    <x-journal.sort-heading field="date" :label="__('Date')" :$sortField :$sortDirection />
                    <x-journal.sort-heading field="entry" :label="__('Entry #')" :$sortField :$sortDirection />
                    @foreach ($this->leadingColumns() as $column)
                        @if ($column === 'posted_on')
                            <x-journal.sort-heading field="posted" :label="$this->columnLabels()[$column]" :$sortField :$sortDirection />
                        @else
                            <th class="px-4 py-2 text-left font-medium whitespace-nowrap text-muted-foreground">{{ $this->columnLabels()[$column] }}</th>
                        @endif
                    @endforeach
                    @if ($showLines)
                        <th class="px-4 py-2 text-right font-medium text-muted-foreground">{{ __('Debit') }}</th>
                        <th class="px-4 py-2 text-right font-medium text-muted-foreground">{{ __('Credit') }}</th>
                    @else
                        <th class="px-4 py-2 text-right font-medium text-muted-foreground">{{ __('Amount') }}</th>
                    @endif
                    @if ($this->showsColumn('status'))
                        <th class="px-4 py-2 text-left font-medium text-muted-foreground">{{ __('Status') }}</th>
                    @endif
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                @forelse ($this->entries as $entry)
                    <tr wire:key="journal-row-{{ $entry->id }}" class="{{ $showLines ? 'bg-muted font-medium' : '' }}" data-test="journal-row">
                        <td class="px-4 py-2 whitespace-nowrap">{{ $entry->entry_date->toDateString() }}</td>
                        <td class="px-4 py-2 font-mono whitespace-nowrap">
                            @if ($this->hidesEntry($entry))
                                {{ $entry->entry_no }}
                            @else
                                <a href="{{ route('journal.show', ['company' => $company->slug, 'entry' => $entry->id]) }}" wire:navigate class="underline" data-test="journal-view">{{ $entry->entry_no }}</a>
                            @endif
                        </td>
                        @foreach ($this->leadingColumns() as $column)
                            @if ($column === 'type' && $this->sourceUrl($entry))
                                <td class="px-4 py-2 whitespace-nowrap"><a href="{{ $this->sourceUrl($entry) }}" wire:navigate class="underline" data-test="journal-source">{{ $this->entryType($entry) }}</a></td>
                            @elseif (in_array($column, ['memo', 'name', 'accounts'], true))
                                <td class="max-w-xs truncate px-4 py-2" title="{{ $this->cell($entry, $column) }}">{{ $this->cell($entry, $column) ?? '—' }}</td>
                            @else
                                <td class="px-4 py-2 whitespace-nowrap">{{ $this->cell($entry, $column) ?? '—' }}</td>
                            @endif
                        @endforeach
                        @if (! $showLines)
                            <td class="px-4 py-2 text-right font-mono">{{ number_format((int) $entry->total_debits_cents / 100, 2) }}</td>
                        @elseif ($this->hidesEntry($entry))
                            {{-- Its lines aren't listed, so its totals stand in for them. --}}
                            <td class="px-4 py-2 text-right font-mono">{{ number_format((int) $entry->total_debits_cents / 100, 2) }}</td>
                            <td class="px-4 py-2 text-right font-mono">{{ number_format($entry->totalCreditsCents() / 100, 2) }}</td>
                        @else
                            <td></td>
                            <td></td>
                        @endif
                        @if ($this->showsColumn('status'))
                            <td class="px-4 py-2">
                                <flux:badge :color="$entry->isVoided() ? 'zinc' : ($entry->isPosted() ? 'green' : 'amber')">{{ $this->entryStatus($entry) }}</flux:badge>
                            </td>
                        @endif
                    </tr>
                    @if ($showLines && ! $this->hidesEntry($entry))
                        @foreach ($entry->lines as $line)
                            <tr wire:key="journal-line-{{ $line->id }}" class="{{ (string) $line->account_id === $accountId ? 'font-medium' : 'text-muted-foreground' }}" data-test="journal-line">
                                <td></td>
                                <td class="px-4 py-1.5" colspan="{{ 1 + count($this->leadingColumns()) }}">
                                    <span class="font-mono">{{ $line->account?->code }}</span> {{ $line->account?->displayName() }}
                                    @if (filled($line->memo) && $line->memo !== $entry->memo)
                                        <span class="ms-2 text-xs text-muted-foreground">{{ $line->memo }}</span>
                                    @endif
                                </td>
                                <td class="px-4 py-1.5 text-right font-mono">{{ $line->debit_cents ? number_format($line->debit_cents / 100, 2) : '' }}</td>
                                <td class="px-4 py-1.5 text-right font-mono">{{ $line->credit_cents ? number_format($line->credit_cents / 100, 2) : '' }}</td>
                                @if ($this->showsColumn('status'))
                                    <td></td>
                                @endif
                            </tr>
                        @endforeach
                    @endif
                @empty
                    <tr><td colspan="20" class="px-4 py-8 text-center text-muted-foreground">{{ $this->activeFilters === [] ? __('No entries yet.') : __('No entries match these filters.') }}</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4 flex flex-wrap items-center justify-between gap-4 text-sm text-muted-foreground">
        <span data-test="journal-count">{{ trans_choice(':count entry|:count entries', $this->entries->total(), ['count' => number_format($this->entries->total())]) }}</span>
        <label class="flex items-center gap-2 whitespace-nowrap">
            {{ __('Rows per page') }}
            <flux:select wire:model.live="perPage" size="sm" data-test="journal-per-page">
                @foreach ([25, 50, 100, 250] as $size)
                    <flux:select.option value="{{ $size }}">{{ $size }}</flux:select.option>
                @endforeach
            </flux:select>
        </label>
        <div class="max-sm:w-full">{{ $this->entries->onEachSide(1)->links() }}</div>
    </div>
</section>
