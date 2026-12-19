<?php

namespace App\Livewire\Concerns;

use App\Models\Company;
use App\Models\GridPreference;

/**
 * A list page's "Columns" menu: which optional columns show, remembered per
 * user and organization in GridPreference. Call restoreGridColumns() from
 * mount() once $company is set, and bind the menu to `visibleColumns`.
 *
 * The component must expose a public Company $company.
 *
 * @property Company $company
 */
trait RemembersGridColumns
{
    /** @var array<int, string> */
    public array $visibleColumns = [];

    /** The grid's stable key in grid_preferences, e.g. `chart_of_accounts`. */
    abstract protected function gridKey(): string;

    /**
     * Every column the menu offers, in display order. Columns that always show
     * are not listed.
     *
     * @return list<string>
     */
    abstract protected function gridColumns(): array;

    /**
     * The columns shown until the user chooses their own.
     *
     * @return list<string>
     */
    abstract protected function defaultGridColumns(): array;

    /**
     * Restore this user's saved choice; no row means the defaults apply.
     * Unknown values are dropped, so a stale row can never render a column the
     * page no longer offers.
     */
    protected function restoreGridColumns(): void
    {
        $saved = auth()->id()
            ? GridPreference::withoutGlobalScopes()
                ->where('company_id', $this->company->id)
                ->where('user_id', auth()->id())
                ->where('grid_key', $this->gridKey())
                ->value('visible_columns')
            : null;

        $this->visibleColumns = is_array($saved)
            ? array_values(array_intersect($this->gridColumns(), $saved))
            : $this->defaultGridColumns();
    }

    public function updatedVisibleColumns(): void
    {
        // The browser can send anything here: keep the columns the menu
        // offers and drop the rest, entries that aren't text included.
        $this->visibleColumns = array_values(array_intersect($this->gridColumns(), array_filter($this->visibleColumns, is_string(...))));

        if (auth()->id() === null) {
            return;
        }

        GridPreference::withoutGlobalScopes()->updateOrCreate([
            'company_id' => $this->company->id,
            'user_id' => auth()->id(),
            'grid_key' => $this->gridKey(),
        ], [
            'visible_columns' => $this->visibleColumns,
        ]);
    }
}
