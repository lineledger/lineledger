<?php

use App\Models\Company;
use App\Services\GlobalSearch;
use App\Support\GlobalSearchResults;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Component;

new class extends Component {
    public ?Company $company = null;

    public string $query = '';

    public function mount(): void
    {
        if (app()->bound('current_company')) {
            $this->company = app('current_company');

            return;
        }

        $this->company = Auth::user()?->currentCompany;
    }

    /**
     * Best matches, then each group, for the search box (GlobalSearch::lookup()).
     */
    #[Computed]
    public function results(): GlobalSearchResults
    {
        if ($this->company === null) {
            return GlobalSearchResults::empty();
        }

        return app(GlobalSearch::class)->lookup($this->query);
    }

    public function clear(): void
    {
        $this->query = '';
    }
}; ?>

<div>
    @if ($this->company !== null)
        <div class="flex items-center gap-2 px-2 py-1 in-data-flux-sidebar-collapsed-desktop:hidden">
            <flux:modal.trigger name="global-search">
                <button
                    type="button"
                    class="flex flex-1 items-center justify-between gap-2 rounded-lg border border-border bg-card px-3 py-1.5 text-sm text-muted-foreground shadow-xs transition hover:bg-muted"
                    data-test="global-search-trigger"
                >
                    <span class="flex items-center gap-2">
                        <flux:icon name="magnifying-glass" class="size-4" />
                        {{ __('Search…') }}
                    </span>
                    <kbd class="rounded border border-border bg-muted px-1.5 py-0.5 font-mono text-[10px] leading-none text-muted-foreground">⌘K</kbd>
                </button>
            </flux:modal.trigger>

            {{-- The calculator is static, so search re-renders must never morph
                 it. Picking a result closes this modal (whose close handler
                 calls clear()) while wire:navigate tears the page down; a
                 morph landing mid-teardown re-initialises the calculator's
                 keys outside their tapeCalculator scope and throws
                 "display / pendingOp is not defined". --}}
            <div wire:ignore class="flex shrink-0" data-test="calculator-island">
                <x-calculator />
            </div>
        </div>

        <flux:modal
            name="global-search"
            class="max-w-4xl! w-screen"
            :closable="false"
            focusable
            x-on:keydown.window.meta.k.prevent="$flux.modal('global-search').show()"
            x-on:keydown.window.ctrl.k.prevent="$flux.modal('global-search').show()"
            x-on:close="$wire.clear()"
        >
            {{-- ↑/↓ move through the results, Enter opens the highlighted one;
                 the top result is highlighted as soon as results arrive. --}}
            <div
                class="space-y-4"
                x-data="{
                    active: 0,
                    count() { return this.$refs.results.querySelectorAll('[data-test=global-search-result]').length },
                    move(step) {
                        const count = this.count();
                        if (count === 0) return;
                        this.active = (this.active + step + count) % count;
                        this.$refs.results.querySelector(`[data-index='${this.active}']`)?.scrollIntoView({ block: 'nearest' });
                    },
                    open() { this.$refs.results.querySelector(`[data-index='${this.active}']`)?.click() },
                }"
                x-on:keydown.down.prevent="move(1)"
                x-on:keydown.up.prevent="move(-1)"
                x-on:keydown.enter.prevent="open()"
            >
                <flux:input
                    wire:model.live.debounce.250ms="query"
                    x-on:input="active = 0"
                    icon="magnifying-glass"
                    :placeholder="__('Search numbers, names, amounts, dates…')"
                    autofocus
                    data-test="global-search-input"
                />

                <div class="max-h-[60vh] overflow-y-auto" role="listbox" x-ref="results" data-test="global-search-results">
                    @php
                        $results = $this->results;
                        $i = 0;
                    @endphp

                    @if (! $results->isEmpty())
                        @if ($results->bestMatches->isNotEmpty())
                            <div class="mb-4" data-test="global-search-best-match">
                                <flux:subheading class="px-2 text-xs uppercase tracking-wide">
                                    {{ \App\Services\GlobalSearch::groupLabel('best_match') }}
                                </flux:subheading>

                                <ul class="mt-1 divide-y divide-border">
                                    {{-- The index is taken outside the tag: a component
                                         attribute expression is evaluated twice. --}}
                                    @foreach ($results->bestMatches as $row)
                                        @php($index = $i++)
                                        <x-global-search.row :row="$row" :index="$index" :show-type="true" />
                                    @endforeach
                                </ul>
                            </div>
                        @endif

                        @foreach ($results->groups as $group => $rows)
                            @if ($rows->isNotEmpty())
                                <div class="mb-4" data-test="global-search-group-{{ $group }}">
                                    <div class="flex items-baseline justify-between gap-2 px-2">
                                        <flux:subheading class="text-xs uppercase tracking-wide">
                                            {{ \App\Services\GlobalSearch::groupLabel($group) }}
                                        </flux:subheading>
                                        @isset($results->viewAll[$group])
                                            <a
                                                href="{{ $results->viewAll[$group] }}"
                                                wire:navigate
                                                x-on:click="$flux.modal('global-search').close()"
                                                class="text-xs text-muted-foreground underline-offset-2 hover:text-foreground hover:underline"
                                                data-test="global-search-view-all"
                                            >{{ __('View all') }} →</a>
                                        @endisset
                                    </div>

                                    <ul class="mt-1 divide-y divide-border">
                                        @foreach ($rows as $row)
                                            @php($index = $i++)
                                            <x-global-search.row :row="$row" :index="$index" />
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                        @endforeach
                    @else
                        <p class="px-2 py-6 text-center text-sm text-muted-foreground">
                            @if (mb_strlen(trim($query)) < 2)
                                {{ __('Type at least 2 characters to search.') }}
                            @else
                                {{ __('No matching records.') }}
                            @endif
                        </p>
                    @endif
                </div>
            </div>
        </flux:modal>
    @endif
</div>
