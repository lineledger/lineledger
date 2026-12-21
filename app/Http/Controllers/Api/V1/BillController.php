<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Purchasing\SaveBill;
use App\Enums\BillStatus;
use App\Http\Api\ListConfig;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreBillRequest;
use App\Http\Requests\Api\V1\UpdateBillRequest;
use App\Http\Resources\Api\V1\BillResource;
use App\Models\Bill;
use App\Services\Posting\BillPoster;
use App\Support\Api\SingleValueParameters;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class BillController extends ApiController
{
    use AppliesApiListFilters;

    public function __construct(protected BillPoster $poster) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Bill::query()->with('lines');

        $this->applyApiListFilters($query, $request, ListConfig::for('bills'));

        // bill_type stays lenient (an unknown type matches nothing), but it is
        // read as text: an array is a 422 on bill_type, like the list's own parameters.
        SingleValueParameters::refuseArrays($request, 'bill_type');

        if ($request->filled('bill_type')) {
            $query->where('bill_type', $request->string('bill_type'));
        }

        return BillResource::collection($this->paginateApi($query, $request));
    }

    public function show(Bill $bill): BillResource
    {
        return new BillResource($bill->load('lines'));
    }

    public function store(StoreBillRequest $request): JsonResponse
    {
        $data = $request->validated();

        $bill = $this->posting(function () use ($data, $request): Bill {
            $bill = app(SaveBill::class)->handle($data);

            if (! $this->wantsDraft($request)) {
                $this->poster->post($bill);
            }

            return $bill->fresh(['lines']);
        });

        return (new BillResource($bill))->response()->setStatusCode(201);
    }

    public function update(UpdateBillRequest $request, Bill $bill): BillResource
    {
        if ($bill->status === BillStatus::Void) {
            $this->conflict('A voided bill cannot be edited.');
        }

        $wasPosted = $bill->journal_entry_id !== null;

        $bill = $this->posting(function () use ($request, $bill, $wasPosted): Bill {
            $bill = app(SaveBill::class)->handle($request->validated(), $bill);

            if ($wasPosted) {
                $this->poster->repost($bill);
            }

            return $bill->fresh(['lines']);
        });

        // Read again: what a save re-opens is settled just after it has committed.
        return new BillResource($bill->fresh(['lines']));
    }

    /**
     * Post a draft, or repost edits to an already-posted bill.
     */
    public function post(Bill $bill): BillResource
    {
        if ($bill->status === BillStatus::Void) {
            $this->conflict('A voided bill cannot be posted.');
        }

        $bill = $this->posting(function () use ($bill): Bill {
            $bill->journal_entry_id !== null
                ? $this->poster->repost($bill)
                : $this->poster->post($bill);

            return $bill->fresh(['lines']);
        });

        // Read again: what a save re-opens is settled just after it has committed.
        return new BillResource($bill->fresh(['lines']));
    }

    /**
     * DELETE: `?permanent=true` deletes the bill as if never entered; without
     * it a draft is deleted and a posted one voided (deprecated: POST …/void).
     */
    public function destroy(Request $request, Bill $bill): JsonResponse
    {
        return $this->destroyDocument(
            $request,
            $bill,
            fn () => $this->poster->void($bill),
            fn () => new BillResource($bill->fresh(['lines'])),
            'Bill is already voided.',
        );
    }

    /**
     * POST …/void: void a posted bill with a reversing journal entry.
     */
    public function void(Bill $bill): JsonResponse
    {
        return $this->voidDocument($bill, fn () => $this->poster->void($bill), fn () => new BillResource($bill->fresh(['lines'])), 'Bill is already voided.');
    }
}
