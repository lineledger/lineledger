<?php

namespace App\Http\Resources\Api\V1;

use App\Http\Resources\Api\V1\Concerns\HasVersionFields;
use App\Models\JournalEntry;
use App\Support\Access\ApiViewer;
use App\Support\Access\PayrollDetail;
use App\Support\Currency;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payroll entry the key's creator can't open (PayrollDetail) reads as it
 * does in the web journal's list: its number, date, status and totals, with
 * "Payroll" for its memo, no lines, and nothing about which entry it reverses.
 * The totals balance and are the real ones, so a client adding entries up
 * still gets the ledger's debits and credits. The lines go altogether, rather
 * than without their names or summed by account: a pay run has a wage and a
 * net-pay line per employee, so each amount is somebody's pay, and with one
 * employee so is the sum.
 *
 * @mixin JournalEntry
 */
class JournalEntryResource extends JsonResource
{
    use HasVersionFields;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $withheld = PayrollDetail::hidesEntry($this->resource, ApiViewer::permissions());

        return [
            'id' => $this->id,
            'entry_no' => $this->entry_no,
            'entry_date' => optional($this->entry_date)->toDateString(),
            'memo' => $withheld ? PayrollDetail::label() : $this->memo,
            'is_posted' => (bool) $this->is_posted,
            'status' => $this->statusLabel(),
            'total_debits_cents' => $this->totalDebitsCents(),
            'total_credits_cents' => $this->totalCreditsCents(),
            'posted_at' => optional($this->posted_at)->toIso8601String(),
            'voided_at' => optional($this->voided_at)->toIso8601String(),
            'reversed_by_entry_id' => $withheld ? null : $this->reversed_by_entry_id,
            'reverses_entry_id' => $withheld ? null : $this->reverses_entry_id,
            'lines' => $withheld ? [] : $this->lines->map(fn ($line) => [
                'id' => $line->id,
                'account_id' => $line->account_id,
                'contact_id' => $line->contact_id,
                'tax_code_id' => $line->tax_code_id,
                'class_id' => $line->class_id,
                'location_id' => $line->location_id,
                'fund_id' => $line->fund_id,
                'debit_cents' => (int) $line->debit_cents,
                'credit_cents' => (int) $line->credit_cents,
                'memo' => $line->memo,
                // The foreign memo: what the line moved in its currency, and the
                // rate (home units per 1 foreign unit). Null / 0 when it has none.
                'currency_code' => $line->currency_code,
                'fx_rate' => $line->fx_rate !== null ? Currency::normalizeRate($line->fx_rate) : null,
                'foreign_debit_cents' => (int) $line->foreign_debit_cents,
                'foreign_credit_cents' => (int) $line->foreign_credit_cents,
            ])->all(),
            ...$this->versionFields(),
            // An integration's own notes can name the person a payroll entry pays.
            ...($withheld ? ['metadata' => (object) []] : []),
        ];
    }

    protected function statusLabel(): string
    {
        if ($this->voided_at !== null) {
            return 'void';
        }

        return $this->is_posted ? 'posted' : 'draft';
    }
}
