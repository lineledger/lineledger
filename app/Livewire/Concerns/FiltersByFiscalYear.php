<?php

namespace App\Livewire\Concerns;

use App\Models\Company;
use App\Support\Reporting\FiscalYear;
use Closure;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

/**
 * The fiscal year picker on the Dashboard and the document lists. It only
 * narrows what the page shows.
 *
 * A choice is shared by every page with the picker, per organization, until the
 * person signs out or a new fiscal year begins. Until someone chooses, each page
 * opens on its own default: the Dashboard on the current year, a list on all
 * years, so that an unpaid invoice from last year stays in view. A year in the
 * URL wins for that page and doesn't change the choice.
 *
 * Call initFiscalYear() from mount() once $company is set, put
 * ->tap($this->inFiscalYear('invoice_date')) on the query, and render
 * <x-fiscal-year.select> and, for a list with nothing in it, <x-fiscal-year.empty>.
 *
 * @property Company $company
 * @property-read list<FiscalYear> $fiscalYears
 * @property-read ?FiscalYear $selectedFiscalYear
 */
trait FiltersByFiscalYear
{
    /** The year's key ({@see FiscalYear::key()}), or "all". */
    #[Url(as: 'fy')]
    public string $fiscalYear = '';

    protected function initFiscalYear(string $default = 'all'): void
    {
        foreach ([$this->fiscalYear, $this->rememberedFiscalYear()] as $choice) {
            if ($this->offersFiscalYear($choice)) {
                $this->fiscalYear = $choice;

                return;
            }
        }

        $this->fiscalYear = $default;
    }

    public function updatedFiscalYear(): void
    {
        if (! $this->offersFiscalYear($this->fiscalYear)) {
            $this->fiscalYear = 'all';
        }

        session()->put($this->fiscalYearSessionKey(), [
            'choice' => $this->fiscalYear,
            'during' => FiscalYear::current($this->company)->start->toDateString(),
        ]);

        unset($this->selectedFiscalYear);

        if (method_exists($this, 'resetPage')) {
            $this->resetPage();
        }
    }

    /** @return list<FiscalYear> */
    #[Computed]
    public function fiscalYears(): array
    {
        return FiscalYear::offered($this->company);
    }

    /** The year the page is narrowed to; null for all years. */
    #[Computed]
    public function selectedFiscalYear(): ?FiscalYear
    {
        foreach ($this->fiscalYears as $year) {
            if ($year->key() === $this->fiscalYear) {
                return $year;
            }
        }

        return null;
    }

    /** Limits a query to the chosen year by its date column, for tap(). */
    protected function inFiscalYear(string $column): Closure
    {
        return function ($query) use ($column): void {
            if ($this->selectedFiscalYear !== null) {
                $query->whereBetween($column, $this->selectedFiscalYear->bounds());
            }
        };
    }

    private function offersFiscalYear(?string $choice): bool
    {
        return $choice === 'all'
            || in_array($choice, array_map(fn (FiscalYear $year): string => $year->key(), $this->fiscalYears), true);
    }

    /** The choice made earlier, unless a new fiscal year has begun since. */
    private function rememberedFiscalYear(): ?string
    {
        $saved = session()->get($this->fiscalYearSessionKey());

        return is_array($saved) && ($saved['during'] ?? null) === FiscalYear::current($this->company)->start->toDateString()
            ? $saved['choice'] ?? null
            : null;
    }

    private function fiscalYearSessionKey(): string
    {
        return 'fiscal_year.'.$this->company->id;
    }
}
