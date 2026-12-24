<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tax\SaveTaxReturn;
use App\Enums\TaxReturnStatus;
use App\Http\Api\ListConfig;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreTaxReturnRequest;
use App\Http\Requests\Api\V1\UpdateTaxReturnRequest;
use App\Http\Resources\Api\V1\TaxReturnResource;
use App\Models\TaxReturn;
use App\Services\Tax\TaxReturnFiler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class TaxReturnController extends ApiController
{
    use AppliesApiListFilters;

    public function __construct(protected TaxReturnFiler $filer) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = TaxReturn::query();

        $this->applyApiListFilters($query, $request, ListConfig::for('tax-returns'));

        return TaxReturnResource::collection($this->paginateApi($query, $request));
    }

    public function show(TaxReturn $taxReturn): TaxReturnResource
    {
        return new TaxReturnResource($taxReturn->load('lines', 'adjustments'));
    }

    /**
     * Create a draft tax return header. Lines are auto-generated only on filing.
     */
    public function store(StoreTaxReturnRequest $request): JsonResponse
    {
        $taxReturn = $this->writing(fn (): TaxReturn => app(SaveTaxReturn::class)->handle($request->validated()));

        return (new TaxReturnResource($taxReturn->fresh(['lines', 'adjustments'])))->response()->setStatusCode(201);
    }

    /**
     * Edit a draft header. Filed or voided returns are immutable.
     */
    public function update(UpdateTaxReturnRequest $request, TaxReturn $taxReturn): TaxReturnResource
    {
        if ($taxReturn->status !== TaxReturnStatus::Draft) {
            $this->conflict('Only draft tax returns can be edited.');
        }

        $taxReturn = $this->writing(fn (): TaxReturn => app(SaveTaxReturn::class)->handle($request->validated(), $taxReturn));

        return new TaxReturnResource($taxReturn->fresh(['lines', 'adjustments']));
    }

    /**
     * File a draft: snapshot the contributing journal lines, post the adjustments
     * coded to other accounts, and lock the period. A return that doesn't agree
     * with the tax payable account is refused (422) unless
     * `accepted_difference_cents` names that exact difference.
     */
    public function file(Request $request, TaxReturn $taxReturn): TaxReturnResource
    {
        if ($taxReturn->status !== TaxReturnStatus::Draft) {
            $this->conflict('Only draft tax returns can be filed.');
        }

        $accepted = $request->validate([
            'accepted_difference_cents' => ['nullable', 'integer'],
        ])['accepted_difference_cents'] ?? null;

        $taxReturn = $this->posting(fn (): TaxReturn => $this->filer->file($taxReturn, $accepted === null ? null : (int) $accepted));

        return new TaxReturnResource($taxReturn->fresh(['lines', 'adjustments']));
    }

    /**
     * Void a filed return, reversing the journal entry its adjustments posted.
     */
    public function void(Request $request, TaxReturn $taxReturn): TaxReturnResource
    {
        if ($taxReturn->status !== TaxReturnStatus::Filed) {
            $this->conflict('Only filed tax returns can be voided.');
        }

        $reason = (string) $request->input('void_reason', 'Voided via API');

        $this->posting(fn () => $this->filer->void($taxReturn, $reason));

        return new TaxReturnResource($taxReturn->fresh(['lines', 'adjustments']));
    }

    /**
     * Delete a draft for good, as Delete on its page does (TransactionDeleter):
     * the return and its adjustments go, and the audit log keeps the record.
     * A voided return goes only with `permanent`, so that a client repeating
     * a DELETE doesn't remove a filing. A filed one is voided first.
     */
    public function destroy(Request $request, TaxReturn $taxReturn): JsonResponse
    {
        $status = $taxReturn->getAttribute('status');

        if ($status === TaxReturnStatus::Filed) {
            $this->conflict('A filed tax return can\'t be deleted; void it first.');
        }

        if ($status === TaxReturnStatus::Void && ! $request->boolean('permanent')) {
            $this->conflict('This tax return is voided. Send permanent=true to delete it for good.');
        }

        return $this->deletePermanently($request, $taxReturn);
    }
}
