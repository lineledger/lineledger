<?php

namespace App\Http\Requests\Api\V1;

use App\Models\BankReconciliation;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;

/**
 * Updates the set of marked (cleared-candidate) lines on an in-progress
 * reconciliation. Provide the full replacement set in `marked_line_ids`.
 * Every id must be a posted journal line on the reconciliation's account that
 * no other reconciliation has cleared.
 */
class UpdateBankReconciliationRequest extends FormRequest
{
    use AcceptsMetadata;

    /** How many lines one query looks up. */
    private const int LOOKUP_CHUNK = 5000;

    /** @var array<int, true>|null */
    private ?array $markableLineIds = null;

    public function authorize(): bool
    {
        return app()->bound('current_api_key');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        // journal_lines has no company_id column; tenancy is enforced by
        // requiring each line to belong to the bound reconciliation's account
        // (the reconciliation itself is already tenant-scoped via route binding).
        $reconciliation = $this->route('bankReconciliation');

        return [
            'marked_line_ids' => ['present', 'array', 'max:100000'],
            'marked_line_ids.*' => [
                'bail',
                'integer',
                // One lookup for the whole list, not a query for each line.
                function (string $attribute, mixed $value, Closure $fail) use ($reconciliation): void {
                    $this->markableLineIds ??= $this->markableLineIds($reconciliation);

                    if (! isset($this->markableLineIds[(int) $value])) {
                        $fail('validation.exists')->translate();
                    }
                },
            ],
        ];
    }

    /**
     * The submitted ids that may be marked on the reconciliation, as keys.
     *
     * @return array<int, true>
     */
    private function markableLineIds(?BankReconciliation $reconciliation): array
    {
        $submitted = $this->input('marked_line_ids');

        $ids = array_unique(array_map('intval', array_filter(
            is_array($submitted) ? $submitted : [],
            fn (mixed $id): bool => filter_var($id, FILTER_VALIDATE_INT) !== false,
        )));

        $markable = [];

        foreach (array_chunk($ids, self::LOOKUP_CHUNK) as $chunk) {
            // Written into the SQL as integers: both databases cap how many
            // values one statement can bind.
            $found = DB::table('journal_lines')
                ->whereIntegerInRaw('id', $chunk)
                ->where('account_id', $reconciliation?->account_id)
                ->where('is_posted', true)
                ->where(fn (Builder $lines) => $lines
                    ->whereNull('bank_reconciliation_id')
                    ->orWhere('bank_reconciliation_id', $reconciliation?->id))
                ->pluck('id');

            foreach ($found as $id) {
                $markable[(int) $id] = true;
            }
        }

        return $markable;
    }
}
