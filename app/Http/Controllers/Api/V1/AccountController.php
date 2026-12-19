<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Accounting\SaveAccount;
use App\Enums\Activity;
use App\Http\Api\ListConfig;
use App\Http\Concerns\AppliesApiListFilters;
use App\Http\Requests\Api\V1\StoreAccountRequest;
use App\Http\Requests\Api\V1\UpdateAccountRequest;
use App\Http\Resources\Api\V1\AccountResource;
use App\Models\Account;
use App\Services\Merge\AccountReferenceRegistry;
use App\Support\Access\ApiViewer;
use App\Support\Api\ProblemType;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

class AccountController extends ApiController
{
    use AppliesApiListFilters;

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = Account::query();

        $config = ListConfig::for('accounts');

        // Sorting by balance would give away the order of balances the
        // key's creator may not see; without View balance it is ignored.
        if (! ApiViewer::canViewBalances(Activity::Accounts)) {
            $config['sortable'] = array_values(array_diff($config['sortable'], ['balance_cents']));
        }

        $this->applyApiListFilters($query, $request, $config);

        return AccountResource::collection($this->paginateApi($query, $request));
    }

    public function show(Account $account): AccountResource
    {
        return new AccountResource($account);
    }

    public function store(StoreAccountRequest $request): JsonResponse
    {
        $account = $this->writing(fn (): Account => app(SaveAccount::class)->handle($request->validated()));

        return (new AccountResource($account))->response()->setStatusCode(201);
    }

    public function update(UpdateAccountRequest $request, Account $account): AccountResource
    {
        $data = $request->validated();

        // System accounts keep their type fixed; reject subtype changes. Code is editable.
        if ($account->is_system && $data['subtype'] !== $account->subtype?->value) {
            throw ValidationException::withMessages(['subtype' => 'A system account\'s type cannot be changed.']);
        }

        // Once an account carries journal lines (draft or posted), its type is
        // frozen — retyping would rewrite every report the lines appear on.
        if ($data['subtype'] !== $account->subtype?->value && $account->journalLines()->exists()) {
            throw ValidationException::withMessages(['subtype' => 'An account with transactions cannot change its type.']);
        }

        $account = $this->writing(fn (): Account => app(SaveAccount::class)->handle($data, $account));

        return new AccountResource($account);
    }

    public function destroy(Account $account): JsonResponse
    {
        if ($account->is_system) {
            $this->conflict(__('This is a system account the app relies on, so it can\'t be deleted.'), ProblemType::DeletionBlocked);
        }

        if ($account->journalLines()->exists()) {
            $this->conflict('Account has transactions; deactivate instead.', ProblemType::DeletionBlocked);
        }

        // Sub-accounts, item and bank-rule defaults, budgets, templates…: a
        // soft-deleted account would leave each of them pointing nowhere.
        $this->refuseWhileReferenced(AccountReferenceRegistry::class, (int) $account->id, __('account'));

        $this->deleteListRecord($account);

        return response()->json(null, 204);
    }
}
