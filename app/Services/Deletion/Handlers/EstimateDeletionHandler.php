<?php

namespace App\Services\Deletion\Handlers;

use App\Enums\DeletableDocumentType;
use App\Services\Deletion\DeletionWork;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Deleting an estimate. It never posts; the invoice or sales order it became
 * is its own document and stays.
 */
final class EstimateDeletionHandler extends DocumentDeletionHandler
{
    public function type(): DeletableDocumentType
    {
        return DeletableDocumentType::Estimate;
    }

    protected function lines(): array
    {
        return ['estimate_lines', 'estimate_id'];
    }

    /** The record of emailing it goes too, and with it the links in those emails. */
    protected function beforePurge(Model $document, DeletionWork $work): void
    {
        DB::table('estimate_emails')->where('estimate_id', $document->getKey())->delete();
    }
}
