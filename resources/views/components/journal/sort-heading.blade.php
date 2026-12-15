@props(['field', 'label', 'sortField', 'sortDirection'])

{{-- A sortable column heading of the journal list; the page's sortBy() flips the direction. --}}
<th
    class="px-4 py-2 text-left font-medium whitespace-nowrap text-muted-foreground"
    aria-sort="{{ $sortField !== $field ? 'none' : ($sortDirection === 'asc' ? 'ascending' : 'descending') }}"
>
    <button type="button" wire:click="sortBy('{{ $field }}')" class="inline-flex items-center gap-1 hover:text-foreground" data-test="journal-sort-{{ $field }}">
        {{ $label }}
        @if ($sortField === $field)
            @if ($sortDirection === 'asc')
                <flux:icon.chevron-up variant="micro" />
            @else
                <flux:icon.chevron-down variant="micro" />
            @endif
        @endif
    </button>
</th>
