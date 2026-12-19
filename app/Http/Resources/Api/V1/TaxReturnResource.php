<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\TaxReturn;
use App\Services\Tax\VatReturnBoxes;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin TaxReturn
 */
class TaxReturnResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'tax_return_no' => $this->tax_return_no,
            'tax_agency_id' => $this->tax_agency_id,
            'period_start' => optional($this->period_start)->toDateString(),
            'period_end' => optional($this->period_end)->toDateString(),
            'status' => $this->status?->value,
            'collected_cents' => (int) $this->collected_cents,
            'paid_cents' => (int) $this->paid_cents,
            'other_adjustments_cents' => (int) $this->other_adjustments_cents,
            'net_cents' => (int) $this->net_cents,
            'adjustment_journal_entry_id' => $this->adjustment_journal_entry_id,
            'reconciliation' => $this->reconciliation,
            // The journal lines left off the return.
            'excluded_journal_line_ids' => array_values(array_map('intval', $this->excluded_journal_line_ids ?? [])),
            // The journal lines ticked as outside HMRC's Flat Rate Scheme.
            'outside_scheme_journal_line_ids' => array_values(array_map('intval', $this->outside_scheme_journal_line_ids ?? [])),
            // Both frozen at filing, so null on a draft: the nine boxes of a
            // UK VAT return, and the Flat Rate Scheme calculation behind them
            // (null as well when the return was not under the scheme).
            'vat_boxes' => $this->frozenVatBoxes(),
            'flat_rate' => $this->frozenFlatRate()?->toArray(),
            'filing_reference' => $this->filing_reference,
            'notes' => $this->notes,
            'filed_at' => optional($this->filed_at)->toIso8601String(),
            'voided_at' => optional($this->voided_at)->toIso8601String(),
            'void_reason' => $this->void_reason,
            'lines' => $this->whenLoaded('lines', fn () => $this->lines->map(fn ($line) => [
                'id' => $line->id,
                'bucket' => $line->bucket,
                'amount_cents' => (int) $line->amount_cents,
                'entry_no' => $line->entry_no,
                'entry_date' => optional($line->entry_date)->toDateString(),
                'journal_entry_id' => $line->journal_entry_id,
                'journal_line_id' => $line->journal_line_id,
                'source_type' => $line->source_type,
                'source_id' => $line->source_id,
                'doc_label' => $line->doc_label,
                'is_reversal' => (bool) $line->is_reversal,
                // How the line was treated under HMRC's Flat Rate Scheme;
                // null on a day off the scheme and on any other return.
                'flat_rate_treatment' => $line->flatRateTreatment()?->value,
            ])->all()),
            'adjustments' => $this->whenLoaded('adjustments', fn () => $this->adjustments->map(fn ($adjustment) => [
                'id' => $adjustment->id,
                'kind' => $adjustment->kind->value,
                'account_id' => (int) $adjustment->account_id,
                'amount_cents' => (int) $adjustment->amount_cents,
                'memo' => $adjustment->memo,
            ])->all()),
            ...$this->versionFields(),
        ];
    }

    /**
     * The nine HMRC boxes frozen when a UK return was filed, or null for a
     * draft and for a return that never had them.
     *
     * @return array<string, int>|null
     */
    private function frozenVatBoxes(): ?array
    {
        // Read through the cast as mixed: most returns have no snapshot.
        $snapshot = $this->resource->getAttribute('vat_boxes');

        return is_array($snapshot) && $snapshot !== []
            ? VatReturnBoxes::fromArray($snapshot)->toArray()
            : null;
    }
}
