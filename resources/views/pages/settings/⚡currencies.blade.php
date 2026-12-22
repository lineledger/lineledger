<?php

use App\Actions\Accounting\EnableCompanyCurrency;
use App\Actions\Accounting\RunHomeCurrencyAdjustment;
use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Exceptions\Posting\PeriodLockedException;
use App\Livewire\Attributes\Requires;
use App\Livewire\Concerns\HandlesPeriodLockOverride;
use App\Models\Company;
use App\Models\CompanyCurrency;
use App\Models\CurrencyRevaluation;
use App\Models\ExchangeRate;
use App\Services\Currency\ExchangeRateService;
use App\Services\Currency\MissingExchangeRateException;
use App\Services\Currency\ExchangeRateDriver;
use App\Support\Currency;
use Carbon\CarbonImmutable;
use Flux\Flux;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Currencies')] class extends Component {
    use HandlesPeriodLockOverride;

    /**
     * How many dates the rate list starts with, and how many more each
     * Show older rates adds: about three months of daily rates.
     */
    private const RATE_DATES_PER_PAGE = 90;

    public Company $company;

    /** How many dates the rate list covers, counting back from the newest. */
    #[Locked]
    public int $rateDates = self::RATE_DATES_PER_PAGE;

    public string $f_currency_code = '';

    // Manual rate override form.
    public string $r_currency_code = '';

    public string $r_rate = '';

    public string $r_date = '';

    // Period-end revaluation.
    public string $reval_date = '';

    public function mount(Company $company): void
    {
        $this->company = $company;
        $this->reval_date = $company->currentDateTime()->endOfMonth()->toDateString();
        $this->r_date = $company->currentDateTime()->toDateString();
    }

    #[Requires(null, PermissionAction::Modify)]
    public function enable(EnableCompanyCurrency $action): void
    {
        $validated = $this->validate([
            'f_currency_code' => ['required', 'string', Rule::in(array_keys($this->availableToAdd()))],
        ]);

        $action->handle($this->company, $validated['f_currency_code']);

        $this->f_currency_code = '';
        unset($this->foreignCurrencies, $this->availableOptions, $this->rateCurrencies, $this->rateHistory);

        Flux::toast(variant: 'success', text: __(':code enabled.', ['code' => $validated['f_currency_code']]));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function deactivate(int $companyCurrencyId): void
    {
        $currency = CompanyCurrency::query()->where('id', $companyCurrencyId)->where('is_home', false)->firstOrFail();
        $currency->update(['is_active' => false]);

        unset($this->foreignCurrencies, $this->availableOptions);

        Flux::toast(variant: 'success', text: __(':code deactivated.', ['code' => $currency->currency_code]));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function reactivate(int $companyCurrencyId, EnableCompanyCurrency $action): void
    {
        $currency = CompanyCurrency::query()->where('id', $companyCurrencyId)->where('is_home', false)->firstOrFail();

        // The enable action turns an existing row back on, keeping its AR/AP
        // control accounts, rather than creating new ones.
        $action->handle($this->company, $currency->currency_code);

        unset($this->foreignCurrencies, $this->availableOptions);

        Flux::toast(variant: 'success', text: __(':code reactivated.', ['code' => $currency->currency_code]));
    }

    #[Requires(null, PermissionAction::Modify)]
    public function saveRate(ExchangeRateService $service): void
    {
        $validated = $this->validate([
            'r_currency_code' => ['required', 'string', Rule::in($this->foreignCodes())],
            'r_rate' => ['required', 'numeric', 'gt:0'],
            'r_date' => ['required', 'date'],
        ]);

        $service->setManualRate(
            $this->company,
            $validated['r_currency_code'],
            $validated['r_rate'],
            CarbonImmutable::parse($validated['r_date']),
        );

        $this->r_rate = '';
        unset($this->rateCurrencies, $this->rateHistory);

        Flux::toast(variant: 'success', text: __('Exchange rate saved.'));
    }

    /**
     * Remove one of this organization's own manual rates. A fetched rate has
     * no organization — every organization on the server reads it — so it is
     * never removable from here, and neither is another organization's rate.
     * Transactions already posted keep the rate they locked.
     */
    #[Requires(null, PermissionAction::Modify)]
    public function deleteRate(int $rateId): void
    {
        $rate = ExchangeRate::query()
            ->where('company_id', $this->company->id)
            ->where('source', ExchangeRate::SOURCE_MANUAL)
            ->findOrFail($rateId);

        $rate->delete();

        unset($this->rateCurrencies, $this->rateHistory);

        Flux::toast(variant: 'success', text: __('Exchange rate removed.'));
    }

    /** Extends the rate list by another block of older dates. */
    public function showOlderRates(): void
    {
        $this->rateDates += self::RATE_DATES_PER_PAGE;

        unset($this->rateHistory);
    }

    #[Requires(Activity::Journal, PermissionAction::Create)]
    public function runRevaluation(RunHomeCurrencyAdjustment $action): void
    {
        $validated = $this->validate(['reval_date' => ['required', 'date']]);

        try {
            $revaluation = $action->handle($this->company, CarbonImmutable::parse($validated['reval_date']));
        } catch (MissingExchangeRateException $e) {
            Flux::toast(variant: 'danger', text: __('Missing a closing rate — enter a manual rate for that date first.'));

            return;
        } catch (PeriodLockedException $e) {
            if (! $this->offerPeriodLockOverride($e, 'runRevaluation')) {
                $this->addError('reval_date', $e->getMessage());
            }

            return;
        } catch (\DomainException $e) {
            Flux::toast(variant: 'danger', text: $e->getMessage());

            return;
        }

        unset($this->recentRevaluations);

        Flux::toast(
            variant: 'success',
            text: $revaluation === null
                ? __('No revaluation needed — balances already match the closing rates.')
                : __('Home currency adjustment posted for :date.', ['date' => $validated['reval_date']]),
        );
    }

    #[Computed]
    public function recentRevaluations()
    {
        return CurrencyRevaluation::query()
            ->where('company_id', $this->company->id)
            ->orderByDesc('as_of_date')
            ->limit(12)
            ->get();
    }

    /**
     * @return array<string, string>
     */
    public function availableToAdd(): array
    {
        // A home currency Money can't represent (set before the two-decimal
        // rule) can't anchor conversions, so nothing is offered.
        if (! Currency::isSelectable((string) $this->company->currency_code)) {
            return [];
        }

        $enabled = $this->company->currencies()->pluck('currency_code')->map(fn ($c) => mb_strtoupper($c))->all();
        $enabled[] = mb_strtoupper((string) $this->company->currency_code);

        return array_filter(
            Currency::selectable(),
            fn (string $label, string $code) => ! in_array($code, $enabled, true),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * @return list<string>
     */
    public function foreignCodes(): array
    {
        return $this->foreignCurrencies->pluck('currency_code')->all();
    }

    #[Computed]
    public function foreignCurrencies()
    {
        return $this->company->currencies()
            ->where('is_home', false)
            ->orderBy('currency_code')
            ->get();
    }

    #[Computed]
    public function availableOptions(): array
    {
        return $this->availableToAdd();
    }

    /**
     * The currencies the rate list has a column for: the organization's
     * foreign currencies, and any other that one of its own manual rates is
     * in, so that every manual rate it could remove stays listed.
     *
     * @return list<string>
     */
    #[Computed]
    public function rateCurrencies(): array
    {
        $manual = ExchangeRate::query()
            ->where('company_id', $this->company->id)
            ->where('source', ExchangeRate::SOURCE_MANUAL)
            ->where('quote_code', $this->homeCode())
            ->distinct()
            ->pluck('base_code');

        return $this->foreignCurrencies->pluck('currency_code')
            ->concat($manual)
            ->map(fn ($code) => mb_strtoupper((string) $code))
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The rate list, one row per date, newest first: date => currency =>
     * the rates on file for it that day, the organization's own first.
     *
     * It covers the newest $rateDates dates that have a rate, and every
     * manual rate of this organization older than those, listed apart as
     * `earlier`. A manual rate keeps applying until a newer one is entered,
     * so one from months ago can still be the rate in use; it has to stay
     * listed to be found and removed.
     *
     * @return array{rows: array<string, array<string, list<ExchangeRate>>>, earlier: array<string, array<string, list<ExchangeRate>>>, older: bool}
     */
    #[Computed]
    public function rateHistory(): array
    {
        if ($this->rateCurrencies === []) {
            return ['rows' => [], 'earlier' => [], 'older' => false];
        }

        // One date more than is shown says whether there are older ones.
        $dates = $this->ratesOnFile()
            ->distinct()
            ->orderByDesc('rate_date')
            ->limit($this->rateDates + 1)
            ->pluck('rate_date');

        $older = $dates->count() > $this->rateDates;
        $since = $older ? CarbonImmutable::parse($dates->get($this->rateDates - 1))->toDateString() : null;

        $rates = $this->ratesOnFile()
            ->when($since !== null, fn (Builder $query) => $query->where('rate_date', '>=', $since))
            ->get();

        $earlier = $since === null ? collect() : ExchangeRate::query()
            ->where('company_id', $this->company->id)
            ->where('source', ExchangeRate::SOURCE_MANUAL)
            ->where('quote_code', $this->homeCode())
            ->whereIn('base_code', $this->rateCurrencies)
            ->where('rate_date', '<', $since)
            ->orderByDesc('rate_date')
            ->limit(100)
            ->get();

        $byDate = function (Collection $rates): array {
            $rows = [];

            foreach ($rates->sortBy([
                fn (ExchangeRate $a, ExchangeRate $b) => ($a->company_id === null) <=> ($b->company_id === null),
                ['id', 'desc'],
            ]) as $rate) {
                $rows[$rate->rate_date->toDateString()][mb_strtoupper($rate->base_code)][] = $rate;
            }

            krsort($rows);

            return $rows;
        };

        return ['rows' => $byDate($rates), 'earlier' => $byDate($earlier), 'older' => $older];
    }

    /**
     * Every rate the list can show: the shared fetched ones and this
     * organization's own, into the home currency, for the list's currencies.
     *
     * @return Builder<ExchangeRate>
     */
    private function ratesOnFile(): Builder
    {
        return ExchangeRate::query()
            ->where(fn ($q) => $q->whereNull('company_id')->orWhere('company_id', $this->company->id))
            ->where('quote_code', $this->homeCode())
            ->whereIn('base_code', $this->rateCurrencies);
    }

    private function homeCode(): string
    {
        return mb_strtoupper((string) $this->company->currency_code);
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Currencies')" :subheading="__('Transact with customers and vendors in foreign currencies. Your books stay in :home.', ['home' => $company->currency_code])" contentClass="max-w-3xl">
        <div class="space-y-8">
            <div>
                <flux:heading size="sm">{{ __('Home currency') }}</flux:heading>
                <flux:text class="mt-1">{{ $company->currency_code }} — {{ \App\Support\Currency::name($company->currency_code) }}</flux:text>
                <flux:text class="mt-1 text-xs text-muted-foreground">{{ __('The home (functional) currency is fixed and cannot be changed.') }}</flux:text>
            </div>

            <flux:separator />

            <div>
                <flux:heading size="sm">{{ __('Foreign currencies') }}</flux:heading>

                @if ($this->foreignCurrencies->isEmpty())
                    <flux:text class="mt-1 text-muted-foreground">{{ __('No foreign currencies enabled yet.') }}</flux:text>
                @else
                    <flux:table class="mt-3">
                        <flux:table.columns>
                            <flux:table.column>{{ __('Currency') }}</flux:table.column>
                            <flux:table.column>{{ __('AR control') }}</flux:table.column>
                            <flux:table.column>{{ __('AP control') }}</flux:table.column>
                            <flux:table.column>{{ __('Status') }}</flux:table.column>
                            <flux:table.column></flux:table.column>
                        </flux:table.columns>
                        <flux:table.rows>
                            @foreach ($this->foreignCurrencies as $currency)
                                <flux:table.row :key="$currency->id">
                                    <flux:table.cell variant="strong">{{ $currency->currency_code }}</flux:table.cell>
                                    <flux:table.cell>{{ $currency->arAccount?->code }}</flux:table.cell>
                                    <flux:table.cell>{{ $currency->apAccount?->code }}</flux:table.cell>
                                    <flux:table.cell>
                                        @if ($currency->is_active)
                                            <flux:badge size="sm" color="green">{{ __('Active') }}</flux:badge>
                                        @else
                                            <flux:badge size="sm" color="zinc">{{ __('Inactive') }}</flux:badge>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell>
                                        @if ($currency->is_active)
                                            @callable($this, 'deactivate')
                                            <flux:button size="xs" variant="ghost" wire:click="deactivate({{ $currency->id }})" wire:confirm="{{ __('Deactivate :code? Existing transactions are unaffected.', ['code' => $currency->currency_code]) }}">{{ __('Deactivate') }}</flux:button>
                                            @endcallable
                                        @else
                                            @callable($this, 'reactivate')
                                            <flux:button size="xs" variant="ghost" wire:click="reactivate({{ $currency->id }})">{{ __('Reactivate') }}</flux:button>
                                            @endcallable
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @endforeach
                        </flux:table.rows>
                    </flux:table>
                @endif

                @if (! empty($this->availableOptions))
                    <form wire:submit="enable" class="mt-4 flex items-end gap-3">
                        <flux:select wire:model="f_currency_code" :label="__('Add a currency')" class="max-w-xs">
                            <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                            @foreach ($this->availableOptions as $code => $label)
                                <flux:select.option :value="$code">{{ $code }} — {{ Currency::name($code) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:button type="submit" variant="primary">{{ __('Enable') }}</flux:button>
                    </form>
                @endif
            </div>

            @if ($this->foreignCurrencies->isNotEmpty())
                <flux:separator />

                <div>
                    <flux:heading size="sm">{{ __('Exchange rates') }}</flux:heading>
                    <flux:text class="mt-1 text-xs text-muted-foreground">{{ ExchangeRateDriver::fetches()
                        ? __('Rates are :home per 1 foreign unit. Daily rates are fetched automatically; enter a manual rate to override.', ['home' => $company->currency_code])
                        : __('Rates are :home per 1 foreign unit. Automatic rates are turned off on this server, so enter each rate here.', ['home' => $company->currency_code]) }}</flux:text>

                    <form wire:submit="saveRate" class="mt-3 flex items-end gap-3">
                        <flux:select wire:model="r_currency_code" :label="__('Currency')" class="max-w-[10rem]">
                            <flux:select.option value="">{{ __('— Select —') }}</flux:select.option>
                            @foreach ($this->foreignCurrencies as $currency)
                                <flux:select.option :value="$currency->currency_code">{{ $currency->currency_code }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="r_rate" :label="__('Rate')" type="text" inputmode="decimal" class="max-w-[8rem]" />
                        <flux:input wire:model="r_date" :label="__('Date')" type="date" class="max-w-[12rem]" />
                        <flux:button type="submit">{{ __('Save rate') }}</flux:button>
                    </form>

                    <flux:text class="mt-2 text-xs text-muted-foreground" data-test="manual-rate-help">
                        {{ __('A manual rate applies from its date until you enter a newer one, and only to transactions entered after you save it.') }}
                        {{ __('To use another rate for one transaction, such as your bank’s, type it in that transaction’s Exchange rate box instead.') }}
                    </flux:text>

                    @php($rateHistory = $this->rateHistory)
                    @if ($rateHistory['rows'] !== [] || $rateHistory['earlier'] !== [])
                        {{-- One row per date, a column per currency. About a week shows at a glance; older days are a scroll away. --}}
                        <div role="region" aria-label="{{ __('Exchange rates') }}" tabindex="0" class="mt-4 max-h-80 overflow-auto rounded-lg border border-border" data-test="exchange-rate-list">
                            <table class="min-w-full border-separate border-spacing-0 text-sm whitespace-nowrap">
                                <thead>
                                    <tr>
                                        <th scope="col" class="sticky top-0 left-0 z-20 bg-muted px-3 py-2 text-start font-medium text-muted-foreground">{{ __('Date') }}</th>
                                        @foreach ($this->rateCurrencies as $code)
                                            <th scope="col" class="sticky top-0 z-10 bg-muted px-3 py-2 text-start font-medium text-muted-foreground" title="{{ Currency::name($code) }}">{{ $code }}</th>
                                        @endforeach
                                    </tr>
                                </thead>
                                @foreach (['rows' => $rateHistory['rows'], 'earlier' => $rateHistory['earlier']] as $group => $rows)
                                    @continue($rows === [])
                                    <tbody wire:key="rate-group-{{ $group }}">
                                        @if ($group === 'earlier')
                                            <tr>
                                                <th scope="rowgroup" colspan="{{ count($this->rateCurrencies) + 1 }}" class="border-t border-border bg-muted px-3 py-2 text-start text-xs font-medium text-muted-foreground" data-test="earlier-manual-rates">{{ __('Older manual rates') }}</th>
                                            </tr>
                                        @endif
                                        @foreach ($rows as $date => $cells)
                                            <tr wire:key="rate-{{ $group }}-{{ $date }}" data-test="rate-row">
                                                <th scope="row" class="sticky left-0 z-1 border-t border-border bg-background px-3 py-2 text-start font-normal tabular-nums">{{ $date }}</th>
                                                @foreach ($this->rateCurrencies as $code)
                                                    <td class="border-t border-border px-3 py-2">
                                                        @forelse ($cells[$code] ?? [] as $rate)
                                                            <div class="flex items-center gap-2">
                                                                <span class="font-medium tabular-nums">{{ rtrim(rtrim($rate->rate, '0'), '.') }}</span>
                                                                {{-- A fetched rate goes unmarked unless another rate shares its cell. --}}
                                                                @if ($rate->source !== ExchangeRate::SOURCE_API || count($cells[$code]) > 1)
                                                                    <flux:badge size="sm" :color="$rate->source === ExchangeRate::SOURCE_MANUAL ? 'blue' : 'zinc'">{{ match ($rate->source) { ExchangeRate::SOURCE_API => __('Automatic'), ExchangeRate::SOURCE_MANUAL => __('Manual'), ExchangeRate::SOURCE_OPENING => __('Opening'), default => ucfirst($rate->source) } }}</flux:badge>
                                                                @endif
                                                                {{-- Only the organization's own manual rates: a fetched rate is shared by every organization. --}}
                                                                @if ($rate->company_id !== null && (int) $rate->company_id === (int) $company->id && $rate->source === ExchangeRate::SOURCE_MANUAL)
                                                                    @callable($this, 'deleteRate')
                                                                    <flux:button size="xs" variant="ghost" wire:click="deleteRate({{ $rate->id }})" wire:confirm="{{ __('Remove the manual :pair rate for :date? Transactions already posted keep the rate they were posted at.', ['pair' => $rate->base_code.' → '.$rate->quote_code, 'date' => $date]) }}" data-test="remove-rate-button">{{ __('Remove') }}</flux:button>
                                                                    @endcallable
                                                                @endif
                                                            </div>
                                                        @empty
                                                            <span class="text-muted-foreground">—</span>
                                                        @endforelse
                                                    </td>
                                                @endforeach
                                            </tr>
                                        @endforeach
                                    </tbody>
                                @endforeach
                            </table>

                            @if ($rateHistory['older'])
                                <div class="sticky left-0 border-t border-border p-2 text-center">
                                    <flux:button size="sm" variant="ghost" wire:click="showOlderRates" data-test="show-older-rates">{{ __('Show older rates') }}</flux:button>
                                </div>
                            @endif
                        </div>
                    @endif
                </div>

                <flux:separator />

                <div>
                    <flux:heading size="sm">{{ __('Period-end revaluation') }}</flux:heading>
                    <flux:text class="mt-1 text-xs text-muted-foreground">{{ __('Restate open foreign balances (AR, AP, bank) at the closing rate as of a date. Posts an unrealized gain/loss entry and an automatic reversal the next day.') }} {{ __('A balance that is already settled is cleared to Exchange Gain or Loss and stays cleared.') }}</flux:text>

                    <form wire:submit="runRevaluation" class="mt-3 flex items-end gap-3">
                        <flux:input wire:model="reval_date" :label="__('As of')" type="date" class="max-w-[12rem]" />
                        <flux:button type="submit">{{ __('Run revaluation') }}</flux:button>
                    </form>

                    @if ($this->recentRevaluations->isNotEmpty())
                        <flux:table class="mt-4">
                            <flux:table.columns>
                                <flux:table.column>{{ __('As of') }}</flux:table.column>
                                <flux:table.column>{{ __('Rates used') }}</flux:table.column>
                                <flux:table.column>{{ __('Entry') }}</flux:table.column>
                            </flux:table.columns>
                            <flux:table.rows>
                                @foreach ($this->recentRevaluations as $reval)
                                    <flux:table.row :key="$reval->id">
                                        <flux:table.cell>{{ $reval->as_of_date->toDateString() }}</flux:table.cell>
                                        <flux:table.cell>
                                            @foreach ($reval->rate_snapshot as $code => $rate)
                                                <flux:badge size="sm" color="zinc">{{ $code }} {{ rtrim(rtrim($rate, '0'), '.') }}</flux:badge>
                                            @endforeach
                                        </flux:table.cell>
                                        <flux:table.cell>{{ $reval->journalEntry?->entry_no }}</flux:table.cell>
                                    </flux:table.row>
                                @endforeach
                            </flux:table.rows>
                        </flux:table>
                    @endif
                </div>
            @endif
        </div>

        <x-period-lock-override :company="$company" :message="$periodLockMessage" />
    </x-pages::settings.layout>
</section>
