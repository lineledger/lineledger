<?php

namespace App\Actions\Payroll;

use App\Models\PayRunLine;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

/**
 * Overrides the calculated deductions of one employee on an unposted pay run, or
 * puts them back. Only what is withheld from the employee can be adjusted; the
 * employer's share stays as calculated.
 */
final class AdjustPayRunLine
{
    /**
     * An override is stored only when it differs from the calculated amount: an
     * equal one is cleared, so the line follows later recalculations.
     *
     * @param  array<string, int>  $amounts  cents keyed by {@see PayRunLine::adjustableComponents()}
     */
    public function handle(PayRunLine $line, array $amounts): PayRunLine
    {
        if (array_diff(array_keys($amounts), $line->adjustableComponents()) !== []) {
            throw new InvalidArgumentException('Not an adjustable deduction for this pay run line.');
        }

        $overrides = [];

        foreach ($amounts as $component => $cents) {
            $overrides[$component] = $cents === (int) $line->{$component.'_computed_cents'} ? null : $cents;
        }

        return $this->store($line, $overrides);
    }

    public function reset(PayRunLine $line): PayRunLine
    {
        return $this->store($line, array_fill_keys(PayRunLine::COMPONENTS, null));
    }

    /**
     * @param  array<string, int|null>  $overrides
     */
    private function store(PayRunLine $line, array $overrides): PayRunLine
    {
        return DB::transaction(function () use ($line, $overrides): PayRunLine {
            $payRun = $line->payRun()->firstOrFail();

            if (! $payRun->status->isEditable()) {
                throw new RuntimeException(__('A posted or voided pay run can’t be adjusted.'));
            }

            foreach ($overrides as $component => $cents) {
                $line->{$component.'_override_cents'} = $cents;
            }

            $line->save();
            $line->refresh();
            $line->recalculateTotals();
            $payRun->recalculateTotals();

            return $line;
        });
    }
}
