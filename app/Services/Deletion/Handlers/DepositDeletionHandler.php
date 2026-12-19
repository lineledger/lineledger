<?php

namespace App\Services\Deletion\Handlers;

use App\Enums\DeletableDocumentType;
use App\Services\Deletion\DeletionWork;
use App\Services\Posting\DepositedReceipts;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Deleting a bank deposit. Its lines are its own, so the payments and sales
 * receipts it held return to Undeposited Funds and can be deposited again.
 */
final class DepositDeletionHandler extends DocumentDeletionHandler
{
    public function type(): DeletableDocumentType
    {
        return DeletableDocumentType::Deposit;
    }

    protected function lines(): array
    {
        return ['deposit_lines', 'deposit_id'];
    }

    protected function contactColumn(): ?string
    {
        return null;
    }

    protected function totalColumn(): string
    {
        return 'amount_cents';
    }

    /**
     * The receipts go back to Undeposited Funds, which is a change to each of
     * them: they can be voided, changed or deposited again. A voided deposit
     * had already let them go.
     */
    protected function beforePurge(Model $document, DeletionWork $work): void
    {
        if ($document->getAttribute('voided_at') !== null) {
            return;
        }

        $lines = DB::table('deposit_lines')->where('deposit_id', $document->getKey())->get(['customer_receipt_id', 'sales_receipt_id']);

        app(DepositedReceipts::class)->markChanged(
            DepositedReceipts::idsOn($lines->map(fn (object $line): array => (array) $line)),
            (int) $document->getAttribute('company_id'),
        );
    }
}
