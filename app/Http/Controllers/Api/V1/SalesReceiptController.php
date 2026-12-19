<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Sales\SaveSalesReceipt;
use App\Enums\SalesReceiptStatus;
use App\Http\Api\ListConfig;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreSalesReceiptRequest;
use App\Http\Requests\Api\V1\UpdateSalesReceiptRequest;
use App\Http\Resources\Api\V1\SalesReceiptResource;
use App\Models\SalesReceipt;
use App\Services\Posting\SalesReceiptPoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Sales receipts: a sale paid on the spot, with no invoice and no receivable
 * (an online order, a counter sale). Not to be confused with /receipts, which
 * are customer payments against invoices ({@see ReceiptController}).
 */
class SalesReceiptController extends ApiController
{
    use AppliesApiListFilters;

    public function __construct(protected SalesReceiptPoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = SalesReceipt::query()->with(SalesReceiptResource::RELATIONS);

        $this->applyApiListFilters($query, $request, ListConfig::for('sales-receipts'));

        return SalesReceiptResource::collection($this->paginateApi($query, $request));
    }

    public function show(SalesReceipt $salesReceipt): SalesReceiptResource
    {
        return new SalesReceiptResource($salesReceipt->load(SalesReceiptResource::RELATIONS));
    }

    public function store(StoreSalesReceiptRequest $request): JsonResponse
    {
        $data = $request->validated();

        $salesReceipt = $this->posting(function () use ($data, $request): SalesReceipt {
            $salesReceipt = app(SaveSalesReceipt::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($salesReceipt);
            }

            return $salesReceipt->fresh(SalesReceiptResource::RELATIONS);
        });

        return (new SalesReceiptResource($salesReceipt))->response()->setStatusCode(201);
    }

    public function update(UpdateSalesReceiptRequest $request, SalesReceipt $salesReceipt): SalesReceiptResource
    {
        if ($salesReceipt->status === SalesReceiptStatus::Void) {
            $this->conflict('A voided sales receipt cannot be edited.');
        }

        $salesReceipt = $this->posting(function () use ($request, $salesReceipt): SalesReceipt {
            $salesReceipt = app(SaveSalesReceipt::class)->handle($request->validated(), $salesReceipt);

            // Asked of the receipt as its locked row has it, not as it was when
            // the request began.
            if ($salesReceipt->journal_entry_id !== null) {
                $this->poster->repost($salesReceipt);
            }

            return $salesReceipt->fresh(SalesReceiptResource::RELATIONS);
        });

        return new SalesReceiptResource($salesReceipt);
    }

    /**
     * Post a draft, or repost edits to an already-posted sales receipt.
     */
    public function post(SalesReceipt $salesReceipt): SalesReceiptResource
    {
        if ($salesReceipt->status === SalesReceiptStatus::Void) {
            $this->conflict('A voided sales receipt cannot be posted.');
        }

        $salesReceipt = $this->posting(function () use ($salesReceipt): SalesReceipt {
            $salesReceipt->journal_entry_id !== null
                ? $this->poster->repost($salesReceipt)
                : $this->poster->post($salesReceipt);

            return $salesReceipt->fresh(SalesReceiptResource::RELATIONS);
        });

        return new SalesReceiptResource($salesReceipt);
    }

    /**
     * DELETE: `?permanent=true` deletes the sales receipt as if never entered;
     * without it a draft is deleted and a posted one voided (deprecated:
     * POST …/void).
     */
    public function destroy(Request $request, SalesReceipt $salesReceipt): JsonResponse
    {
        return $this->destroyDocument(
            $request,
            $salesReceipt,
            fn () => $this->poster->void($salesReceipt),
            fn () => new SalesReceiptResource($salesReceipt->fresh(SalesReceiptResource::RELATIONS)),
            'Sales receipt is already voided.',
        );
    }

    /**
     * POST …/void: void a posted sales receipt with a reversing journal entry.
     */
    public function void(SalesReceipt $salesReceipt): JsonResponse
    {
        return $this->voidDocument($salesReceipt, fn () => $this->poster->void($salesReceipt), fn () => new SalesReceiptResource($salesReceipt->fresh(SalesReceiptResource::RELATIONS)), 'Sales receipt is already voided.');
    }
}
