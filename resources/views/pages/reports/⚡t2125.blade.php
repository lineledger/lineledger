<?php

use App\Concerns\ExportsInDocumentLanguage;
use App\Concerns\HasCustomReportHeader;
use App\Concerns\HasReportDateRange;
use App\Concerns\Memorizable;
use App\Enums\CcaClass;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\Asset;
use App\Models\AssetCategory;
use App\Models\CcaPool;
use App\Models\Company;
use App\Rules\MoneyString;
use App\Services\Reporting\CsvExporter;
use App\Services\Reporting\GifiStatementBuilder;
use App\Services\Reporting\PdfExporter;
use App\Services\Tax\CcaCalculator;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('T2125 Business Activities')] class extends Component {
    use ExportsInDocumentLanguage;
    use HasCustomReportHeader;
    use HasReportDateRange;
    use Memorizable;

    /** Amortization of intangible and of tangible assets. */
    private const array AMORTIZATION_LINES = ['8570', '8670'];

    public Company $company;

    /** @var array<string, string> opening UCC in dollars for the input fields, by CcaClass::fieldKey() */
    public array $openingDollars = [];

    /** The tax year the opening balances on screen belong to. */
    #[Locked]
    public ?int $openingYear = null;

    public function mount(Company $company): void
    {
        abort_unless($company->filesT2125(), 404);

        $this->company = $company;
        $this->initReportDateRange('this_fiscal_year');
        $this->applyMemorized((int) request('memorized'));
        $this->hydrateOpeningUcc();
    }

    protected function reportKey(): string
    {
        return 'reports.t2125';
    }

    /** The year the fiscal period ends in, which is the tax year its income belongs to. */
    public function taxYear(): int
    {
        return CarbonImmutable::parse($this->endDate)->year;
    }

    /** Picking another period shows the opening balances of its own year. */
    public function rendering(): void
    {
        if ($this->openingYear !== $this->taxYear()) {
            $this->hydrateOpeningUcc();
            $this->resetErrorBag();
        }
    }

    private function hydrateOpeningUcc(): void
    {
        $this->openingYear = $this->taxYear();

        $this->openingDollars = CcaPool::query()
            ->where('company_id', $this->company->id)
            ->where('tax_year', $this->openingYear)
            ->get()
            ->mapWithKeys(fn (CcaPool $pool) => [$pool->cca_class->fieldKey() => Money::fromCents($pool->opening_ucc_cents)->toDecimalString()])
            ->all();
    }

    #[Computed]
    public function report(): array
    {
        return app(GifiStatementBuilder::class)->build(
            $this->company,
            CarbonImmutable::parse($this->startDate),
            CarbonImmutable::parse($this->endDate),
        );
    }

    #[Computed]
    public function cca(): array
    {
        $schedule = app(CcaCalculator::class)->schedule(
            $this->company,
            $this->taxYear(),
            CarbonImmutable::parse($this->startDate),
            CarbonImmutable::parse($this->endDate),
        );

        $schedule['notes'] = [...$schedule['notes'], ...$this->amortizationNotes()];

        // Re-key by class for easy lookup in the all-classes worksheet.
        $schedule['byClass'] = collect($schedule['rows'])->keyBy('class')->all();

        return $schedule;
    }

    /**
     * The amortization the books already deduct. CCA is claimed instead of it, so net
     * income after CCA adds it back: only one of the two reduces taxable income.
     */
    private function bookAmortization(): int
    {
        return (int) collect($this->report['is']['halves'])
            ->flatMap(fn (array $half): array => $half['sections'])
            ->flatMap(fn (array $section): array => $section['lines'])
            ->whereIn('code', self::AMORTIZATION_LINES)
            ->sum('amount');
    }

    /**
     * The register's depreciation accounts whose amount is on some other line, so it
     * can't be told from ordinary expenses and added back.
     *
     * @return list<string>
     */
    private function amortizationNotes(): array
    {
        $depreciationAccounts = Asset::query()->whereNotNull('depreciation_expense_account_id')->distinct()->pluck('depreciation_expense_account_id')
            ->merge(AssetCategory::query()->whereNotNull('default_depreciation_expense_account_id')->pluck('default_depreciation_expense_account_id'));

        return collect($this->report['is']['halves'])
            ->flatMap(fn (array $half): array => $half['sections'])
            ->flatMap(fn (array $section): array => $section['lines'])
            ->whereNotIn('code', self::AMORTIZATION_LINES)
            ->flatMap(fn (array $line): array => array_map(fn (array $account): array => [...$account, 'line' => $line['code']], $line['accounts']))
            ->filter(fn (array $account): bool => $account['amount'] !== 0 && $depreciationAccounts->contains($account['id']))
            ->map(fn (array $account): string => __('The depreciation account :account is on line :line, so its amount is still taken off net income after CCA, on top of the CCA. Set its GIFI line to 8570 or 8670, the two amortization lines, and it is added back.', [
                'account' => trim($account['code'].' '.$account['name']),
                'line' => $account['line'],
            ]))
            ->values()
            ->all();
    }

    private function netAfterCca(): int
    {
        return $this->report['is']['net_income'] + $this->bookAmortization() - $this->cca['total_cca_cents'];
    }

    #[Requires(null, PermissionAction::Modify)]
    public function saveOpeningUcc(string $class): void
    {
        $ccaClass = CcaClass::tryFrom($class);
        if ($ccaClass === null) {
            return;
        }

        $key = $ccaClass->fieldKey();

        $this->validate([
            "openingDollars.{$key}" => [
                'bail', 'nullable', 'string', 'max:15', new MoneyString,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (Money::fromString($value)->isNegative()) {
                        $fail(__('The opening UCC can’t be less than zero.'));
                    }
                },
            ],
        ], attributes: ["openingDollars.{$key}" => __('Opening UCC')]);

        $opening = Money::tryFromString($this->openingDollars[$key] ?? '') ?? Money::zero();

        CcaPool::query()->updateOrCreate(
            ['company_id' => $this->company->id, 'tax_year' => $this->openingYear, 'cca_class' => $ccaClass->value],
            ['opening_ucc_cents' => $opening->cents],
        );

        $this->openingDollars[$key] = $opening->toDecimalString();

        unset($this->cca);

        Flux::toast(variant: 'success', text: __('Opening UCC saved.'));
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: int|null}>
     */
    private function exportRows(): array
    {
        $r = $this->report;
        $rows = [];

        foreach ($r['is']['halves'] as $half) {
            foreach ($half['sections'] as $section) {
                foreach ($section['lines'] as $line) {
                    $rows[] = [__('Income & expenses'), $line['code'], __($line['label']), $line['amount']];
                }
            }
        }
        $rows[] = [__('Income & expenses'), '', __('Net income before CCA'), $r['is']['net_income']];

        foreach ($this->cca['rows'] as $row) {
            $rows[] = [__('CCA'), $row['class'], $row['label'], $row['cca_cents']];
        }
        $rows[] = [__('CCA'), '', __('Total CCA'), $this->cca['total_cca_cents']];

        // A period shorter than 12 months: the most that can be claimed if it is the whole fiscal period.
        if ($this->cca['prorated_days'] !== null) {
            $prorated = ' × '.$this->cca['prorated_days'].' ÷ 365';

            foreach ($this->cca['rows'] as $row) {
                $rows[] = [__('CCA'), $row['class'], $row['label'].$prorated, $row['prorated_cents']];
            }
            $rows[] = [__('CCA'), '', __('Total CCA').$prorated, $this->cca['total_prorated_cents']];
        }

        if ($this->bookAmortization() !== 0) {
            $rows[] = [__('CCA'), '', __('Book amortization added back (lines 8570 and 8670)'), $this->bookAmortization()];
        }

        $rows[] = [__('CCA'), '', __('Net income after CCA'), $this->netAfterCca()];

        foreach ($this->cca['notes'] as $note) {
            $rows[] = [__('Notes'), '', $note, null];
        }

        foreach ($r['bs']['halves'] as $half) {
            foreach ($half['sections'] as $section) {
                foreach ($section['lines'] as $line) {
                    $rows[] = [__('Balance Sheet'), $line['code'], __($line['label']), $line['amount']];
                }
            }
        }

        return $rows;
    }

    #[Requires(null, PermissionAction::Print)]
    public function exportCsv()
    {
        return app(CsvExporter::class)->stream(
            "t2125-{$this->taxYear()}.csv",
            ['Section', 'Code', 'Description', 'Amount'],
            collect($this->exportRows())->map(fn (array $r) => [$r[0], $r[1], $r[2], $r[3] === null ? '' : CsvExporter::cents($r[3])]),
        );
    }

    #[Requires(null, PermissionAction::Print)]
    public function exportPdf()
    {
        return $this->inDocumentLanguage(function () {
            return app(PdfExporter::class)->download('pdf.reports.t2125', [
                'company' => $this->company,
                'report' => $this->report,
                'cca' => $this->cca,
                'bookAmortization' => $this->bookAmortization(),
                'netAfterCca' => $this->netAfterCca(),
                'period' => __('Tax year').' '.$this->taxYear().' · '.$this->startDate.' '.__('to').' '.$this->endDate,
                'title' => $this->effectiveTitle(__('T2125 Business Activities')),
            ], "t2125-{$this->taxYear()}.pdf");
        });
    }
}; ?>

<section class="w-full">
    <x-reports.control-bar
        :title="$this->effectiveTitle(__('T2125 Business Activities'))"
        :subtitle="$company->name.' · '.__('Statement of Business or Professional Activities')"
        mode="range"
        :title-editable="true"
        :memorizable="true"
        :exports="['csv', 'pdf']"
    />

    @include('partials.reports.gifi-statement-readonly', [
        'report' => $this->report,
        'bsHeading' => __('Part 5 — Balance sheet'),
        'isHeading' => __('Parts 3 & 4 — Income and expenses'),
    ])

    {{-- ───────────────── Part 7 — Capital cost allowance (Area A) ───────────────── --}}
    <div class="mb-8">
        <flux:heading size="lg" class="mb-1">{{ __('Part 7 — Capital cost allowance (Area A)') }}</flux:heading>
        <flux:subheading class="mb-3">{{ __('Enter the opening UCC for each class. Additions are the assets in your register put in service from :start to :end.', ['start' => $startDate, 'end' => $endDate]) }}</flux:subheading>

        <div class="overflow-x-auto rounded-lg border border-border">
            <table class="w-full text-sm" data-test="t2125-cca">
                <thead class="bg-muted">
                    <tr>
                        <th class="px-3 py-2 text-left font-medium text-muted-foreground">{{ __('Class') }}</th>
                        <th class="px-3 py-2 text-right font-medium text-muted-foreground">{{ __('Rate') }}</th>
                        <th class="px-3 py-2 text-right font-medium text-muted-foreground">{{ __('Opening UCC') }}</th>
                        <th class="px-3 py-2 text-right font-medium text-muted-foreground">{{ __('Additions') }}</th>
                        <th class="px-3 py-2 text-right font-medium text-muted-foreground">{{ __('Base amount for CCA') }}</th>
                        <th class="px-3 py-2 text-right font-medium text-muted-foreground">{{ __('CCA') }}</th>
                        <th class="px-3 py-2 text-right font-medium text-muted-foreground">{{ __('Closing UCC') }}</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    @foreach (\App\Enums\CcaClass::cases() as $class)
                        @php($row = $this->cca['byClass'][$class->value] ?? null)
                        <tr wire:key="cca-{{ $class->value }}" data-test="t2125-cca-row">
                            <td class="px-3 py-2">{{ $class->label() }}</td>
                            <td class="px-3 py-2 text-right font-mono">{{ number_format($class->rate() * 100, 0) }}%</td>
                            <td class="px-3 py-2 text-right">
                                <flux:input
                                    type="text" inputmode="decimal"
                                    wire:model="openingDollars.{{ $class->fieldKey() }}"
                                    wire:change="saveOpeningUcc('{{ $class->value }}')"
                                    class="max-w-32 text-right"
                                    data-test="t2125-opening-ucc"
                                />
                                <flux:error name="openingDollars.{{ $class->fieldKey() }}" />
                            </td>
                            <td class="px-3 py-2 text-right font-mono">{{ number_format(($row['additions_cents'] ?? 0) / 100, 2) }}</td>
                            <td class="px-3 py-2 text-right font-mono">{{ number_format(($row['base_cents'] ?? 0) / 100, 2) }}</td>
                            <td class="px-3 py-2 text-right font-mono">{{ number_format(($row['cca_cents'] ?? 0) / 100, 2) }}
                                @if (($row['prorated_cents'] ?? 0) > 0)
                                    <div class="whitespace-nowrap text-xs text-muted-foreground" data-test="t2125-prorated">× {{ $this->cca['prorated_days'] }} ÷ 365 = {{ number_format($row['prorated_cents'] / 100, 2) }}</div>
                                @endif
                            </td>
                            <td class="px-3 py-2 text-right font-mono">{{ number_format(($row['closing_cents'] ?? 0) / 100, 2) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-muted">
                    <tr class="font-semibold">
                        <td class="px-3 py-2" colspan="5">{{ __('Total CCA') }}</td>
                        <td class="px-3 py-2 text-right font-mono">
                            <span data-test="t2125-total-cca">{{ number_format($this->cca['total_cca_cents'] / 100, 2) }}</span>
                            @if (($this->cca['total_prorated_cents'] ?? 0) > 0)
                                <div class="whitespace-nowrap text-xs" data-test="t2125-total-prorated">× {{ $this->cca['prorated_days'] }} ÷ 365 = {{ number_format($this->cca['total_prorated_cents'] / 100, 2) }}</div>
                            @endif
                        </td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @if ($this->cca['notes'] !== [])
            <flux:callout variant="warning" icon="exclamation-triangle" class="mt-4" :heading="__('Check before you rely on this schedule')" data-test="t2125-cca-notes">
                <flux:callout.text>
                    <p class="font-semibold" data-test="t2125-cca-main-note">{{ $this->cca['notes'][0] }}</p>
                    <ul class="mt-2 list-disc space-y-1 ps-5">
                        @foreach (array_slice($this->cca['notes'], 1) as $note)
                            <li>{{ $note }}</li>
                        @endforeach
                    </ul>
                </flux:callout.text>
            </flux:callout>
        @endif

        <div class="mt-4 flex justify-end">
            <div class="rounded-lg border border-border bg-muted/40 px-4 py-3 text-right">
                <div class="text-xs uppercase tracking-wide text-muted-foreground">{{ __('Net income after CCA') }}</div>
                <div class="font-mono text-lg font-semibold" data-test="t2125-net-after-cca">
                    {{ number_format($this->netAfterCca() / 100, 2) }}
                </div>
                @if ($this->bookAmortization() !== 0)
                    <div class="mt-1 text-xs text-muted-foreground" data-test="t2125-book-amortization">
                        {{ __('Book amortization added back (lines 8570 and 8670)') }}: {{ number_format($this->bookAmortization() / 100, 2) }}
                    </div>
                @endif
            </div>
        </div>
    </div>
</section>
