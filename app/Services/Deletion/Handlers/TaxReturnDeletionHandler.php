<?php

namespace App\Services\Deletion\Handlers;

use App\Enums\DeletableDocumentType;
use App\Enums\TaxReturnStatus;
use App\Models\TaxAgency;
use App\Models\TaxReturn;
use App\Services\Deletion\DeletionBlocker;
use App\Services\Deletion\DeletionWork;
use App\Services\Deletion\SnapshotValue;
use App\Services\Tax\TaxReturnCalculator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a draft or voided tax return. A draft is a header and its
 * adjustments, which never reached the ledger. A voided one also takes the
 * lines filing froze and, when filing posted one, the adjustment entry with
 * the void's reversal; the deletion record keeps what was filed, and by whom.
 *
 * A filed return is a legal filing that locks its period, so it is refused:
 * void it first, which is the deliberate step that releases the period.
 *
 * The refusal has to come from the status. TransactionDeleter tells a draft
 * from a posted document by its journal entries, and a return filed with no
 * adjustment to post has none: without this check it would pass for a draft.
 */
final class TaxReturnDeletionHandler extends DocumentDeletionHandler
{
    /**
     * The totals already worked out, by return id: a delete asks for them
     * three times, and the ledger does not move in between.
     *
     * @var array<int, array{collected_cents: int, paid_cents: int, other_adjustments_cents: int, net_cents: int}>
     */
    private array $figures = [];

    public function __construct(private readonly TaxReturnCalculator $calculator) {}

    public function type(): DeletableDocumentType
    {
        return DeletableDocumentType::TaxReturn;
    }

    protected function lines(): ?array
    {
        return null;
    }

    protected function contactColumn(): ?string
    {
        return null;
    }

    protected function totalColumn(): string
    {
        return 'net_cents';
    }

    public function journalEntryIds(Model $document): array
    {
        $entryId = $document->getAttribute('adjustment_journal_entry_id');

        return $entryId !== null ? [(int) $entryId] : [];
    }

    public function blockers(Model $document): array
    {
        $this->own($document);

        $status = $this->status($document);
        $blockers = [];

        // Only filing posts the adjustment entry, so a return that holds one
        // was filed whatever its status says.
        if ($status === TaxReturnStatus::Filed || ($status === TaxReturnStatus::Draft && $document->getAttribute('adjustment_journal_entry_id') !== null)) {
            $blockers[] = new DeletionBlocker(__('A filed return is a legal filing: void it first, then it can be deleted.'));
        } elseif ($status !== TaxReturnStatus::Draft && ($status !== TaxReturnStatus::Void || $document->getAttribute('deleted_at') !== null)) {
            // Nobody asked to delete a voided return that is only hidden, so
            // the upgrade's purge of hidden drafts must not take it.
            $blockers[] = new DeletionBlocker(__('A hidden return that was filed is kept as the record of the filing.'));
        }

        // Payments are only recorded against a filed return. One found here,
        // whatever its status and even if an earlier release hid it, would
        // otherwise go with the return through the foreign key's cascade.
        $payments = DB::table('tax_return_payments')
            ->where('tax_return_id', $document->getKey())
            ->orderBy('id')
            ->get(['id', 'payment_no', 'deleted_at']);

        foreach ($payments as $payment) {
            $blockers[] = $this->blocker(
                $document,
                __('Tax payment :no is recorded against this return. Delete the payment first.', ['no' => (string) $payment->payment_no]),
                'tax-returns.payments.show',
                ['tax_return' => $document->getKey(), 'payment' => $payment->id],
                $payment->deleted_at,
            );
        }

        return $blockers;
    }

    public function summary(Model $document): array
    {
        return [
            ...parent::summary($document),
            'contact_name' => $this->agencyName($document),
            'total_cents' => $this->figures($document)['net_cents'],
        ];
    }

    protected function extraSnapshot(Model $document): array
    {
        $companyId = (int) $document->getAttribute('company_id');
        $adjustments = DB::table('tax_return_adjustments')
            ->where('tax_return_id', $document->getKey())
            ->orderBy('line_order')
            ->orderBy('id')
            ->get(['kind', 'account_id', 'amount_cents', 'memo']);
        $accounts = DB::table('accounts')
            ->where('company_id', $companyId)
            ->whereIn('id', $adjustments->pluck('account_id')->unique()->all())
            ->get(['id', 'code', 'name'])
            ->keyBy('id');
        $notes = $this->stringOrNull($document->getAttribute('notes'));
        $figures = $this->figures($document);

        return [
            // The record page shows the snapshot's memo.
            'memo' => $notes,
            'notes' => $notes,
            'period_start' => SnapshotValue::date($document->getAttribute('period_start')),
            'period_end' => SnapshotValue::date($document->getAttribute('period_end')),
            'tax_agency' => $this->agencyName($document),
            'filing_reference' => $this->stringOrNull($document->getAttribute('filing_reference')),
            // In place of the stored total the shared snapshot read.
            'total_cents' => $figures['net_cents'],
            ...$figures,
            'adjustments' => $adjustments
                ->map(fn (object $row): array => [
                    'kind' => (string) $row->kind,
                    'account_code' => $accounts->get($row->account_id)->code ?? null,
                    'account_name' => $accounts->get($row->account_id)->name ?? null,
                    'amount_cents' => (int) $row->amount_cents,
                    'memo' => $row->memo,
                ])
                ->all(),
            'excluded_journal_line_ids' => array_values(array_map('intval', (array) ($document->getAttribute('excluded_journal_line_ids') ?? []))),
            ...($this->status($document) === TaxReturnStatus::Void ? $this->filing($document) : []),
        ];
    }

    /**
     * What a voided return's filing froze, and who filed and voided it. The
     * lines take the shape the record page lists.
     *
     * @return array<string, mixed>
     */
    private function filing(Model $document): array
    {
        $users = DB::table('users')
            ->whereIn('id', array_filter([$document->getAttribute('filed_by_user_id'), $document->getAttribute('voided_by_user_id')]))
            ->pluck('name', 'id');

        return [
            'filed_at' => SnapshotValue::stamp($document->getAttribute('filed_at')),
            'filed_by' => $users->get($document->getAttribute('filed_by_user_id')),
            'voided_by' => $users->get($document->getAttribute('voided_by_user_id')),
            'void_reason' => $this->stringOrNull($document->getAttribute('void_reason')),
            'reconciliation' => $document->getAttribute('reconciliation'),
            'vat_boxes' => $document->getAttribute('vat_boxes'),
            'flat_rate' => $document->getAttribute('flat_rate'),
            'lines' => DB::table('tax_return_lines')
                ->where('tax_return_id', $document->getKey())
                ->orderBy('line_order')
                ->orderBy('id')
                ->get(['entry_no', 'entry_date', 'doc_label', 'bucket', 'amount_cents'])
                ->map(fn (object $row): array => [
                    'description' => (string) $row->doc_label,
                    'entry_no' => (string) $row->entry_no,
                    'entry_date' => SnapshotValue::date($row->entry_date),
                    'bucket' => (string) $row->bucket,
                    'line_total_cents' => (int) $row->amount_cents,
                ])
                ->all(),
        ];
    }

    /**
     * The foreign keys cascade, but a delete cleans up what it owns itself.
     * A draft has no snapshot lines: they are written at filing.
     */
    protected function beforePurge(Model $document, DeletionWork $work): void
    {
        DB::table('tax_return_adjustments')->where('tax_return_id', $document->getKey())->delete();
        DB::table('tax_return_lines')->where('tax_return_id', $document->getKey())->delete();
    }

    /**
     * The return's totals as its page shows them. A draft keeps no snapshot:
     * its columns hold what its last save worked out, and its page works them
     * out again from the ledger each time, so the record of a deleted draft
     * does too. Otherwise it could state figures nobody saw when deleting.
     *
     * The stored columns stand in for a return that is not a draft (they were
     * frozen at filing) and for one whose agency is gone, which leaves nothing
     * to work the figures out from.
     *
     * @return array{collected_cents: int, paid_cents: int, other_adjustments_cents: int, net_cents: int}
     */
    private function figures(Model $document): array
    {
        $key = (int) $document->getKey();

        if (isset($this->figures[$key])) {
            return $this->figures[$key];
        }

        $live = $document instanceof TaxReturn
            && $this->status($document) === TaxReturnStatus::Draft
            && $document->getAttribute('adjustment_journal_entry_id') === null
            && $document->taxAgency !== null
                ? $this->calculator->forReturn($document)
                : null;

        return $this->figures[$key] = [
            'collected_cents' => $live->collectedCents ?? (int) $document->getAttribute('collected_cents'),
            'paid_cents' => $live->paidCents ?? (int) $document->getAttribute('paid_cents'),
            'other_adjustments_cents' => $live->otherAdjustmentsCents ?? (int) $document->getAttribute('other_adjustments_cents'),
            'net_cents' => $live->netCents ?? (int) $document->getAttribute('net_cents'),
        ];
    }

    private function status(Model $document): ?TaxReturnStatus
    {
        $status = $document->getAttribute('status');

        return $status instanceof TaxReturnStatus ? $status : TaxReturnStatus::tryFrom((string) $status);
    }

    private function agencyName(Model $document): ?string
    {
        $agencyId = $document->getAttribute('tax_agency_id');

        return $agencyId !== null
            ? $this->stringOrNull(TaxAgency::withoutGlobalScopes()->whereKey($agencyId)->value('name'))
            : null;
    }
}
