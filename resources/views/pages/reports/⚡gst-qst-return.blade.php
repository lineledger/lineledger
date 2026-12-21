<?php

use App\Enums\JurisdictionCapability;
use App\Enums\PermissionAction;
use App\Livewire\Attributes\Requires;
use App\Models\Company;
use App\Models\TaxAgency;
use App\Rules\MoneyString;
use App\Services\Reporting\CsvExporter;
use App\Services\Tax\GstQstReturn;
use App\Services\Tax\GstQstReturnCalculator;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

new #[Title('GST/HST and QST Return (FPZ-500)')] class extends Component {
    public Company $company;

    /** @var list<int> the agencies whose tax goes on lines 103 to 107 */
    #[Url(as: 'gst')]
    public array $gstAgencyIds = [];

    #[Url(as: 'qst')]
    public ?int $qstAgencyId = null;

    #[Url(as: 'start')]
    public string $startDate = '';

    #[Url(as: 'end')]
    public string $endDate = '';

    /**
     * What is typed for the lines the books don't hold — instalments, rebates,
     * and adjustments when no tax return is saved for the period — as decimal
     * strings. Only used to finish the calculation; never saved.
     *
     * @var array<int, string>
     */
    public array $entered = [104 => '', 107 => '', 110 => '', 111 => '', 204 => '', 207 => '', 210 => '', 211 => ''];

    public function mount(Company $company): void
    {
        // Revenu Québec's combined return means nothing outside Québec.
        abort_unless($company->supports(JurisdictionCapability::GstQstReturn), 403, __('The GST/HST and QST return is only available for organizations in Québec.'));

        $this->company = $company;

        // Default to the last complete quarter, as the VAT Return does.
        if ($this->startDate === '' || $this->endDate === '') {
            $previous = $this->company->currentDateTime()->startOfQuarter()->subQuarter();
            $this->startDate = $previous->toDateString();
            $this->endDate = $previous->endOfQuarter()->toDateString();
        }

        $calculator = app(GstQstReturnCalculator::class);

        if ($this->qstAgencyId === null || ! $this->agencies->contains('id', $this->qstAgencyId)) {
            $this->qstAgencyId = $calculator->defaultQstAgency($company)?->id;
        }

        $this->gstAgencyIds = $this->knownGstAgencyIds($this->gstAgencyIds);

        if ($this->gstAgencyIds === []) {
            $this->gstAgencyIds = $calculator->defaultGstAgencies($company, $this->qstAgency)->pluck('id')->map(fn ($id) => (int) $id)->all();
        }
    }

    /**
     * @return Collection<int, TaxAgency>
     */
    #[Computed]
    public function agencies(): Collection
    {
        return TaxAgency::query()->orderBy('name')->get();
    }

    #[Computed]
    public function qstAgency(): ?TaxAgency
    {
        return $this->agencies->firstWhere('id', $this->qstAgencyId);
    }

    /**
     * @return Collection<int, TaxAgency>
     */
    #[Computed]
    public function gstAgencies(): Collection
    {
        return $this->agencies->whereIn('id', $this->gstAgencyIds)->values();
    }

    /**
     * The agencies that can be picked for the GST/HST: every one but the QST
     * agency.
     *
     * @return Collection<int, TaxAgency>
     */
    #[Computed]
    public function gstCandidates(): Collection
    {
        return $this->agencies->reject(fn (TaxAgency $agency) => $agency->id === $this->qstAgencyId)->values();
    }

    /**
     * Why the return can't be worked out, or null when it can.
     */
    #[Computed]
    public function problem(): ?string
    {
        $start = $this->parsedDate($this->startDate);
        $end = $this->parsedDate($this->endDate);

        return match (true) {
            $this->qstAgency === null => 'no-qst-agency',
            $this->gstAgencies->isEmpty() => 'no-gst-agency',
            $this->gstAgencies->contains('payable_account_id', $this->qstAgency->payable_account_id) => 'shared-account',
            ! $start || ! $end || $end->lt($start) => 'bad-period',
            default => null,
        };
    }

    #[Computed]
    public function figures(): ?GstQstReturn
    {
        if ($this->problem !== null) {
            return null;
        }

        return app(GstQstReturnCalculator::class)->calculate(
            $this->company,
            $this->gstAgencies,
            $this->qstAgency,
            CarbonImmutable::parse($this->startDate),
            CarbonImmutable::parse($this->endDate),
        );
    }

    /**
     * The typed amounts in cents. One that doesn't parse, or is below zero,
     * counts as zero (the field shows why).
     *
     * @return array<int, int>
     */
    #[Computed]
    public function typed(): array
    {
        $cents = [];

        foreach (GstQstReturn::TYPED_LINES as $line) {
            $cents[$line] = max(Money::tryFromString((string) ($this->entered[$line] ?? ''))?->cents ?? 0, 0);
        }

        return $cents;
    }

    /**
     * Snap the period to a quarter offset from the current one (0 = this
     * quarter, -1 = the last one).
     */
    public function useQuarter(int $offset): void
    {
        $quarter = $this->company->currentDateTime()->startOfQuarter()->addQuarters($offset);

        $this->startDate = $quarter->toDateString();
        $this->endDate = $quarter->endOfQuarter()->toDateString();
        unset($this->problem, $this->figures);
    }

    public function updated(string $property): void
    {
        if (str_starts_with($property, 'gstAgencyIds')) {
            $this->gstAgencyIds = $this->knownGstAgencyIds($this->gstAgencyIds);
        }

        if ($property === 'qstAgencyId') {
            $this->gstAgencyIds = $this->knownGstAgencyIds($this->gstAgencyIds);
        }

        unset($this->qstAgency, $this->gstAgencies, $this->gstCandidates, $this->problem, $this->figures, $this->typed);

        if (str_starts_with($property, 'entered')) {
            $this->validate(['entered.*' => [MoneyString::notNegative()]]);
        }
    }

    #[Requires(null, PermissionAction::Print)]
    public function exportCsv()
    {
        $figures = $this->figures;

        if (! $figures) {
            return null;
        }

        $rows = collect($figures->lines($this->typed))
            ->map(fn (int $cents, int $line) => ['Line '.$line, GstQstReturn::lineLabel($line), CsvExporter::cents($cents)])
            ->values()
            ->concat(collect($figures->boxes($this->typed))->map(fn (array $box) => [
                $box['box'] !== null ? 'Box '.$box['box'] : '',
                $box['label'],
                CsvExporter::cents($box['cents']),
            ]));

        return app(CsvExporter::class)->stream(
            "gst-qst-return-{$this->startDate}-{$this->endDate}.csv",
            ['Line', 'Description', 'Amount ('.$this->company->currency_code.')'],
            $rows,
        );
    }

    /**
     * The GST/HST agencies asked for that exist and aren't the QST agency.
     *
     * @param  array<mixed>  $ids
     * @return list<int>
     */
    private function knownGstAgencyIds(array $ids): array
    {
        return collect($ids)
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id !== $this->qstAgencyId && $this->agencies->contains('id', $id))
            ->unique()
            ->values()
            ->all();
    }

    private function parsedDate(string $value): ?CarbonImmutable
    {
        try {
            return $value !== '' ? CarbonImmutable::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }
}; ?>

<section class="w-full">
    @php
        $symbol = $company->currencySymbol();
        $money = fn (int $cents): string => ($cents < 0 ? '-' : '').$symbol.number_format(abs($cents) / 100, 2);
    @endphp
    <div class="mb-6 flex flex-wrap items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('GST/HST and QST Return (FPZ-500)') }}</flux:heading>
            <flux:subheading>{{ __('Revenu Québec’s combined return, worked out from your books for the period, with the line numbers of the online return.') }}</flux:subheading>
        </div>
        <div class="flex flex-wrap items-end gap-2">
            @if ($this->agencies->count() > 1)
                <flux:select wire:model.live="qstAgencyId" :label="__('QST agency')" class="max-w-[260px]" data-test="fpz-qst-agency">
                    @foreach ($this->agencies as $agencyOption)
                        <flux:select.option :value="$agencyOption->id">{{ $agencyOption->label() }}</flux:select.option>
                    @endforeach
                </flux:select>
            @endif
            <flux:input type="date" wire:model.live="startDate" :label="__('Start')" class="max-w-[180px]" data-test="fpz-start" />
            <flux:input type="date" wire:model.live="endDate" :label="__('End')" class="max-w-[180px]" data-test="fpz-end" />
            <flux:dropdown align="end">
                <flux:button variant="filled" icon="calendar" icon:trailing="chevron-down">{{ __('Quarter') }}</flux:button>
                <flux:menu>
                    <flux:menu.item wire:click="useQuarter(-1)" data-test="fpz-last-quarter">{{ __('Last quarter') }}</flux:menu.item>
                    <flux:menu.item wire:click="useQuarter(0)" data-test="fpz-this-quarter">{{ __('This quarter') }}</flux:menu.item>
                </flux:menu>
            </flux:dropdown>
            @callable($this, 'exportCsv')
            <flux:button variant="primary" icon="arrow-down-tray" wire:click="exportCsv" data-test="fpz-csv">{{ __('CSV') }}</flux:button>
            @endcallable
        </div>
    </div>

    @if ($this->gstCandidates->count() > 1)
        <div class="mb-6" data-test="fpz-gst-agencies">
            <flux:checkbox.group wire:model.live="gstAgencyIds" :label="__('GST/HST agencies')">
                @foreach ($this->gstCandidates as $candidate)
                    <flux:checkbox :value="$candidate->id" :label="$candidate->label()" />
                @endforeach
            </flux:checkbox.group>
            <flux:text class="mt-1 text-xs text-muted-foreground">{{ __('Tick every agency that holds GST or HST codes. Their tax all goes on lines 103 to 107.') }}</flux:text>
        </div>
    @endif

    @if ($this->company->isSetUpAsCharity())
        <flux:callout icon="exclamation-triangle" variant="warning" class="mb-6" data-test="fpz-charity">
            <flux:callout.text>{{ __('Charities generally use the net tax calculation method for charities, which works these lines out differently. This page uses the regular method.') }}</flux:callout.text>
        </flux:callout>
    @endif

    @switch($this->problem)
        @case('no-qst-agency')
            <flux:callout icon="information-circle" variant="secondary" data-test="fpz-no-qst-agency">
                <flux:callout.text>{{ __('Set up Revenu Québec as a tax agency, with your QST code, to see this return.') }}</flux:callout.text>
            </flux:callout>
            @break
        @case('no-gst-agency')
            <flux:callout icon="information-circle" variant="secondary" data-test="fpz-no-gst-agency">
                <flux:callout.text>{{ __('Choose the agency that holds your GST and HST codes to see this return.') }}</flux:callout.text>
            </flux:callout>
            @break
        @case('shared-account')
            <flux:callout icon="exclamation-triangle" variant="warning" data-test="fpz-shared-account">
                <flux:callout.text>{{ __('The GST/HST and QST agencies post to the same payable account, so their tax can’t be told apart. Give each agency its own payable account under Settings → Lists → Tax codes.') }}</flux:callout.text>
            </flux:callout>
            @break
        @case('bad-period')
            <flux:callout icon="exclamation-triangle" variant="warning" data-test="fpz-bad-period">
                <flux:callout.text>{{ __('Choose a period whose end is on or after its start.') }}</flux:callout.text>
            </flux:callout>
            @break
    @endswitch

    @if ($figures = $this->figures)
        @php
            $typed = $this->typed;
            $lines = $figures->lines($typed);
            $balance = $figures->balanceCents($typed);
            $rebatesTooLarge = $figures->rebatesTooLarge($typed);
            $businessNumber = $this->gstAgencies->pluck('registration_number')->filter()->first() ?: $company->tax_number;
            $qstNumber = $this->qstAgency?->registration_number;
            $groups = [
                ['heading' => null, 'lines' => [101], 'side' => null],
                ['heading' => __('GST/HST'), 'lines' => range(103, 113), 'side' => $figures->gst],
                ['heading' => __('QST'), 'lines' => range(203, 213), 'side' => $figures->qst],
            ];
        @endphp

        <dl class="mb-6 grid gap-x-6 gap-y-2 rounded-lg border border-border px-4 py-3 text-sm sm:grid-cols-2 lg:grid-cols-4" data-test="fpz-header">
            <div>
                <dt class="text-muted-foreground">{{ __('Organization') }}</dt>
                <dd class="font-medium">{{ $company->name }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ __('Business number (RT)') }}</dt>
                <dd class="font-mono" data-test="fpz-business-number">{{ filled($businessNumber) ? $businessNumber : __('Not set') }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ __('QST number (TQ)') }}</dt>
                <dd class="font-mono" data-test="fpz-qst-number">{{ filled($qstNumber) ? $qstNumber : __('Not set') }}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">{{ __('Reporting period, GST/HST and QST') }}</dt>
                <dd class="font-mono" data-test="fpz-period">{{ __(':start to :end', ['start' => $startDate, 'end' => $endDate]) }}</dd>
            </div>
        </dl>

        <div class="grid gap-6 xl:grid-cols-3">
            <div class="xl:col-span-2">
                <flux:heading size="lg" class="mb-2">{{ __('Detailed calculation') }}</flux:heading>
                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="w-20 px-4 py-2 text-left">{{ __('Line') }}</th>
                                <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                                <th class="w-48 px-4 py-2 text-right">{{ __('Amount') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($groups as $group)
                                @if ($group['heading'])
                                    <tr class="bg-muted/60">
                                        <th colspan="3" class="px-4 py-2 text-left font-semibold">{{ $group['heading'] }}</th>
                                    </tr>
                                @endif
                                @foreach ($group['lines'] as $line)
                                    @continue($line % 100 === 2)
                                    <tr @class(['bg-muted/40 font-semibold' => in_array($line, [109, 113, 209, 213], true)]) data-test="fpz-line-{{ $line }}">
                                        <td class="px-4 py-2 font-mono">{{ $line }}</td>
                                        <td class="px-4 py-2">
                                            {{ GstQstReturn::lineLabel($line) }}
                                            @isset(GstQstReturn::FORMULAS[$line])
                                                <span class="ms-1 font-mono text-xs text-muted-foreground">({{ GstQstReturn::FORMULAS[$line] }})</span>
                                            @endisset
                                        </td>
                                        <td class="px-4 py-2 text-right font-mono" data-test="fpz-line-{{ $line }}-amount">
                                            @if ($figures->isTyped($line))
                                                <x-amount-input model="entered.{{ $line }}" modifiers=".live.debounce.500ms" class:input="text-right" placeholder="0.00" :aria-label="__('Line :line', ['line' => $line])" data-test="fpz-input-{{ $line }}" />
                                                <flux:error name="entered.{{ $line }}" />
                                            @else
                                                {{ $money($lines[$line]) }}
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                @if ($group['side']?->fromSavedReturns())
                                    <tr>
                                        <td colspan="3" class="px-4 py-2 text-xs text-muted-foreground" data-test="fpz-from-return-{{ $group['lines'][0] }}">
                                            {{ __('Lines :first to :last come from the tax return saved for this period:', ['first' => $group['lines'][0], 'last' => $group['lines'][0] + 4]) }}
                                            @foreach ($group['side']->returns as $savedReturn)
                                                <flux:link :href="route('tax-returns.show', ['company' => $company, 'tax_return' => $savedReturn])" wire:navigate>{{ $savedReturn->tax_return_no }}</flux:link>
                                                ({{ $savedReturn->status->label() }}){{ $loop->last ? '' : ',' }}
                                            @endforeach
                                        </td>
                                    </tr>
                                @endif
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <flux:heading size="lg" class="mb-2">{{ __('Return boxes') }}</flux:heading>
                <div class="overflow-x-auto rounded-lg border border-border">
                    <table class="w-full text-sm">
                        <thead class="bg-muted">
                            <tr>
                                <th class="w-16 px-4 py-2 text-left">{{ __('Box') }}</th>
                                <th class="px-4 py-2 text-left">{{ __('Description') }}</th>
                                <th class="px-4 py-2 text-right">{{ __('Amount') }}</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            @foreach ($figures->boxes($typed) as $box)
                                <tr @class(['bg-muted/40 font-semibold' => $box['box'] === null]) data-test="fpz-box-{{ $box['key'] }}">
                                    <td class="px-4 py-2 font-mono">{{ $box['box'] }}</td>
                                    <td class="px-4 py-2">{{ $box['label'] }}</td>
                                    <td class="px-4 py-2 text-right font-mono" data-test="fpz-box-{{ $box['key'] }}-amount">{{ $money($box['cents']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        @foreach ($rebatesTooLarge as $line)
            <flux:callout icon="exclamation-triangle" variant="warning" class="mt-4" data-test="fpz-rebate-{{ $line }}">
                <flux:callout.text>{{ __('Revenu Québec lets line :rebate only reduce a positive amount on line :net.', ['rebate' => $line, 'net' => $line - 2]) }}</flux:callout.text>
            </flux:callout>
        @endforeach

        <div class="mt-4 space-y-2 text-sm text-muted-foreground">
            <p class="font-medium text-foreground" data-test="fpz-summary">
                @if ($balance < 0)
                    {{ __('Revenu Québec owes you :amount for this period.', ['amount' => $money(-$balance)]) }}
                @else
                    {{ __('You owe Revenu Québec :amount for this period.', ['amount' => $money($balance)]) }}
                @endif
            </p>
            <p data-test="fpz-line-101-note">{{ __('Line 101 is the sales in your books for the period: what your income accounts took in, credits less debits, without the GST/HST and QST. Other Income accounts (interest, gains) and the opening balance are left out. Change it on your return if your income accounts hold amounts that aren’t supplies, such as grants or donations.') }}</p>
            <p>{{ __('Lines 103 and 106 are the GST and HST collected on your sales and paid on your purchases, from the GST/HST agency’s payable account, for every GST and HST rate. Lines 203 and 206 are the same for the QST. A credit memo lowers the tax collectible and a vendor credit the ITCs or ITRs.') }}</p>
            <p data-test="fpz-adjustments-note">{{ __('When a tax return is saved in LineLedger for an agency and exactly this period, that agency’s lines come from it: what it leaves off stays off, and each adjustment goes on line 104 or 204 when it raises the tax owed, on line 107 or 207 when it lowers it. Otherwise type any adjustments yourself.') }}</p>
            <p>{{ __('LineLedger records no instalments or rebates, so type them on lines 110, 111, 210 and 211. What you type here completes the calculation and is not saved.') }}</p>
            <p data-test="fpz-method-note">{{ __('This is the regular method. It does not work out the net tax calculation method for charities or the Quick Method, nor Part 2 (taxable real property, emission allowances and imported taxable supplies).') }}</p>
            <p data-test="fpz-filing-note">{{ __('LineLedger does not file this return. Since 2024 Revenu Québec mails the paper FPZ-500 only to charities; everyone else files online, in My Account for businesses, where the return uses these same line numbers. Check the figures before you file.') }}</p>
            <p>
                <flux:link :href="route('tax-returns.index', $company)" wire:navigate>{{ __('Tax returns') }}</flux:link>
                ·
                <flux:link :href="route('reports.sales-tax', ['company' => $company, 'start' => $startDate, 'end' => $endDate])" wire:navigate>{{ __('Sales Tax report') }}</flux:link>
                ·
                <flux:link href="https://www.revenuquebec.ca/en/online-services/forms-and-publications/fpz-2034-g-v/guide-to-detailed-gst/hst-and-qst-calculations-and-the-return-respecting-taxable-real-property-immovables-taxable-carbon-emission-allowances-and-imported-taxable-supplies/" target="_blank" rel="noopener">{{ __('Revenu Québec’s guide to the lines (FPZ-2034.G-V)') }}</flux:link>
            </p>
        </div>
    @endif
</section>
