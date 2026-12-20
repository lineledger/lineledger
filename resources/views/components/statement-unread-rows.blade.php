{{--
    Rows of a bank statement file that couldn't be read, with what the file says in
    them and why (App\Enums\StatementRowProblem). `meta` is the import's parse_meta.
--}}
@props(['meta'])

@php
    $rows = $meta['unread_rows'] ?? [];
    $count = (int) ($meta['unread_count'] ?? 0);
@endphp

@if ($count > 0)
    <flux:callout {{ $attributes }} variant="warning" icon="exclamation-triangle" data-test="unread-rows">
        <flux:callout.heading>{{ trans_choice('{1} :count row of the file could not be read|[2,*] :count rows of the file could not be read', $count, ['count' => $count]) }}</flux:callout.heading>
        <flux:callout.text>
            <p>{{ $slot }}</p>
            <div class="mt-3 max-h-72 overflow-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs uppercase">
                        <tr>
                            <th class="py-1 pe-3">{{ __('Row') }}</th>
                            <th class="py-1 pe-3">{{ __('Date') }}</th>
                            <th class="py-1 pe-3">{{ __('Description') }}</th>
                            <th class="py-1 pe-3 text-right">{{ __('Amount') }}</th>
                            <th class="py-1">{{ __('Problem') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr class="border-t border-border align-top">
                                <td class="py-1 pe-3">{{ $row['row'] ?? '' }}</td>
                                <td class="py-1 pe-3 whitespace-nowrap">{{ $row['date'] }}</td>
                                <td class="py-1 pe-3">{{ $row['description'] }}</td>
                                <td class="py-1 pe-3 text-right font-mono whitespace-nowrap">{{ $row['amount'] }}</td>
                                <td class="py-1">{{ \App\Enums\StatementRowProblem::tryFrom($row['problem'])?->label() }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($count > count($rows))
                    <p class="mt-2">{{ __('Only the first :count are listed.', ['count' => count($rows)]) }}</p>
                @endif
            </div>
        </flux:callout.text>
    </flux:callout>
@endif
