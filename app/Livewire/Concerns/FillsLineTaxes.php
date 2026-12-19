<?php

namespace App\Livewire\Concerns;

/**
 * Fills the lines of a document form that have no tax with a pair of default
 * codes (e.g. GST and QST), as when the customer is picked. A tax already on a
 * line stays.
 *
 * The host declares `public array $lines`, each line carrying `tax_code_id` and
 * `secondary_tax_code_id`, and a recalcLine() method.
 */
trait FillsLineTaxes
{
    /**
     * @param  array{0: ?int, 1: ?int}  $taxCodeIds  As TaxCode::defaultsForSales() returns them.
     */
    protected function fillBlankLineTaxes(array $taxCodeIds): void
    {
        if ($taxCodeIds[0] === null) {
            return;
        }

        foreach (array_keys($this->lines) as $i) {
            if (empty($this->lines[$i]['tax_code_id'])) {
                [$this->lines[$i]['tax_code_id'], $this->lines[$i]['secondary_tax_code_id']] = $taxCodeIds;
                $this->recalcLine($i);
            }
        }
    }
}
