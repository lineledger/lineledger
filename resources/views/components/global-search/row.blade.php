{{-- One global-search result (GlobalSearchResult). $index is its place in the
     keyboard order, which the search box's Alpine `active` follows; $showType
     prefixes the type ("Cheque") where the row sits outside its own group.
     <x-global-search.row :row="$row" :index="$i" :show-type="true" /> --}}
@props(['row', 'index', 'showType' => false])

<li>
    <a
        href="{{ $row->url }}"
        wire:navigate
        x-on:click="$flux.modal('global-search').close()"
        x-on:mouseenter="active = {{ $index }}"
        x-bind:class="active === {{ $index }} && 'bg-muted'"
        x-bind:aria-selected="active === {{ $index }} ? 'true' : 'false'"
        role="option"
        data-index="{{ $index }}"
        class="flex items-center justify-between gap-3 rounded px-2 py-2 hover:bg-muted"
        data-test="global-search-result"
    >
        <div class="min-w-0">
            <div class="flex min-w-0 items-baseline gap-2">
                @if ($showType && $row->typeLabel && $row->typeLabel !== $row->label)
                    <span class="shrink-0 text-xs text-muted-foreground">{{ $row->typeLabel }}</span>
                @endif
                <span class="truncate font-mono text-sm font-medium">{{ $row->label }}</span>
                @if ($row->date)
                    <span class="shrink-0 text-xs tabular-nums text-muted-foreground">{{ $row->date }}</span>
                @endif
            </div>
            @if ($row->secondary || $row->context)
                <div class="truncate text-xs text-muted-foreground">
                    @if ($row->secondary)<span class="text-foreground/80">{{ $row->secondary }}</span>@endif
                    @if ($row->secondary && $row->context)<span aria-hidden="true"> · </span>@endif
                    @if ($row->context)<span>{{ $row->context }}</span>@endif
                </div>
            @endif
        </div>

        <div class="flex shrink-0 items-center gap-3 text-xs">
            @if ($row->meta)
                <flux:badge size="sm" :color="$row->metaColor ?? 'zinc'">{{ $row->meta }}</flux:badge>
            @endif
            @if ($row->amountCents !== null)
                <span class="font-mono text-sm tabular-nums">{{ number_format($row->amountCents / 100, 2) }}</span>
            @endif
        </div>
    </a>
</li>
