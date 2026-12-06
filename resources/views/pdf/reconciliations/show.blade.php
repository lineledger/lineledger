@extends('pdf.reports._layout', [
    'title' => __('Bank Reconciliation'),
    'period' => $rec->statement_date->toDateString(),
    'metaLines' => array_filter([
        ($rec->account?->code ?? '').' — '.($rec->account?->displayName() ?? ''),
        __('Status: :status', ['status' => $rec->status->label()]),
        $rec->completed_at ? __('Completed: :date', ['date' => $rec->completed_at->toDateTimeString()]).($rec->completedBy ? ' — '.$rec->completedBy->name : '') : null,
        ($currency ?? null) !== null ? __('Amounts in :currency', ['currency' => $currency]) : null,
    ]),
])

@section('content')
<table class="data" style="margin-bottom: 14px;">
    <thead>
        <tr><th colspan="2">{{ __('Summary') }}</th></tr>
    </thead>
    <tbody>
        <tr><td>{{ __('Beginning balance') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($rec->beginning_balance_cents / 100, 2) }}</td></tr>
        <tr><td>{{ __('Ending balance') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($rec->ending_balance_cents / 100, 2) }}</td></tr>
        <tr><td>{{ __('Service charge') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($rec->service_charge_cents / 100, 2) }}</td></tr>
        <tr><td>{{ __('Interest earned') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($rec->interest_earned_cents / 100, 2) }}</td></tr>
        <tr><td>{{ __('Cleared deposits (:count)', ['count' => $detail['deposits']->count()]) }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($detail['deposits_total_cents'] / 100, 2) }}</td></tr>
        <tr><td>{{ __('Cleared payments (:count)', ['count' => $detail['payments']->count()]) }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($detail['payments_total_cents'] / 100, 2) }}</td></tr>
        <tr class="subtotal"><td>{{ __('Cleared balance') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($clearedBalance / 100, 2) }}</td></tr>
        <tr class="total"><td>{{ __('Difference') }}</td><td class="num @if ($difference !== 0) neg @endif">{{ \App\Support\DocumentNumbers::number($difference / 100, 2) }}</td></tr>
    </tbody>
</table>

<h2 style="font-size: 13px; margin: 14px 0 4px 0;">{{ __('Deposits and Other Credits') }}</h2>
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Entry #') }}</th>
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Amount') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($detail['deposits'] as $line)
            <tr>
                <td>{{ $line->journalEntry->entry_date->toDateString() }}</td>
                <td>{{ $line->journalEntry->entry_no }}</td>
                <td>{{ $line->memo ?? $line->journalEntry->memo }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number(((int) $line->reconcile_amount_cents) / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="4" style="text-align:center; color:#6b7280;">{{ __('Nothing cleared on this side.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr><td colspan="3" style="text-align:right;">{{ __('Subtotal') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($detail['deposits_total_cents'] / 100, 2) }}</td></tr>
    </tfoot>
</table>

<h2 style="font-size: 13px; margin: 14px 0 4px 0;">{{ \App\Support\Locales::name($company->jurisdiction->chequeLabel('section')) }}</h2>
<table class="data">
    <thead>
        <tr>
            <th>{{ __('Date') }}</th>
            <th>{{ __('Entry #') }}</th>
            <th>{{ __('Memo') }}</th>
            <th class="num">{{ __('Amount') }}</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($detail['payments'] as $line)
            <tr>
                <td>{{ $line->journalEntry->entry_date->toDateString() }}</td>
                <td>{{ $line->journalEntry->entry_no }}</td>
                <td>{{ $line->memo ?? $line->journalEntry->memo }}</td>
                <td class="num">{{ \App\Support\DocumentNumbers::number(((int) $line->reconcile_amount_cents) / 100, 2) }}</td>
            </tr>
        @empty
            <tr><td colspan="4" style="text-align:center; color:#6b7280;">{{ __('Nothing cleared on this side.') }}</td></tr>
        @endforelse
    </tbody>
    <tfoot>
        <tr><td colspan="3" style="text-align:right;">{{ __('Subtotal') }}</td><td class="num">{{ \App\Support\DocumentNumbers::number($detail['payments_total_cents'] / 100, 2) }}</td></tr>
    </tfoot>
</table>
@endsection
