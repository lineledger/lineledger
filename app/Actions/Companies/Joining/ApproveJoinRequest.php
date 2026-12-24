<?php

namespace App\Actions\Companies\Joining;

use App\Actions\Access\AssignMemberRoles;
use App\Enums\CompanyRole;
use App\Enums\SecurityEvent;
use App\Enums\SensitiveFeature;
use App\Exceptions\Security\TwoFactorRequiredException;
use App\Models\Company;
use App\Models\CompanyJoinRequest;
use App\Models\Membership;
use App\Models\MembershipRole;
use App\Models\Role;
use App\Models\User;
use App\Notifications\Companies\JoinRequestApproved;
use App\Services\Audit\SecurityLogRecorder;
use App\Support\Access\PermissionSet;
use App\Support\Security\SensitiveFeatureGate;
use App\Support\Sso\JoinableCompanies;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Let someone who asked into the organization with the chosen roles, under the
 * rules an invitation follows: nobody gives permissions they don't hold, and
 * two-factor where the installation asks for it.
 *
 * Authorization (Invitations: Create) is the caller's job.
 */
class ApproveJoinRequest
{
    public function __construct(
        private readonly SecurityLogRecorder $recorder,
        private readonly SensitiveFeatureGate $gate,
    ) {}

    /**
     * @param  list<int>  $roleIds
     *
     * @throws TwoFactorRequiredException
     * @throws ValidationException
     */
    public function handle(Company $company, User $actor, CompanyJoinRequest $request, array $roleIds): Membership
    {
        abort_unless($request->company_id === $company->id, 404);

        $this->gate->ensure(SensitiveFeature::Invitations, $company, $actor);

        $roles = AssignMemberRoles::rolesIn($company, $roleIds);
        $mine = $actor->permissions($company);
        $proposed = PermissionSet::union(...$roles->map(fn (Role $role): PermissionSet => $role->permissionSet())->all());

        if (! $mine->isOwner() && ! $proposed->isSubsetOf($mine)) {
            throw ValidationException::withMessages(['roles' => __('You can only give someone permissions you hold yourself.')]);
        }

        [$user, $membership] = DB::transaction(function () use ($company, $actor, $request, $roles): array {
            // As they stand now: it may have been withdrawn or answered since
            // the page loaded, and the account changed since it was made.
            $current = CompanyJoinRequest::query()->pending()->lockForUpdate()->find($request->getKey());
            $user = $current !== null ? User::query()->lockForUpdate()->find($current->user_id) : null;

            if ($current === null || $user === null) {
                throw ValidationException::withMessages(['roles' => __('This request is no longer waiting for an answer.')]);
            }

            if ($user->isDisabled() || ! $user->hasVerifiedEmail()) {
                throw ValidationException::withMessages(['roles' => __('This account is disabled or its email address isn’t verified, so it can’t join.')]);
            }

            // Their address may have changed since, or the domain been removed.
            if (! JoinableCompanies::accepts($company, $user)) {
                throw ValidationException::withMessages(['roles' => __('This person’s email address isn’t at a domain that may ask to join. Invite them instead.')]);
            }

            $membership = $company->memberships()->firstOrCreate(
                ['user_id' => $user->id],
                ['role' => CompanyRole::Custom, 'sections' => null],
            );

            // Someone who joined another way meanwhile keeps the access they have.
            if ($membership->wasRecentlyCreated) {
                $now = now();
                MembershipRole::query()->insert($roles->map(fn (Role $role): array => [
                    'company_id' => $company->id,
                    'company_member_id' => $membership->id,
                    'role_id' => $role->id,
                    'assigned_by_user_id' => $actor->id,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            $current->delete();

            return [$user, $membership];
        });

        if ($membership->wasRecentlyCreated) {
            $user->notify(new JoinRequestApproved($company));

            $this->recorder->record(SecurityEvent::CompanyJoinRequestApproved, $actor, metadata: [
                'company_id' => $company->id,
                'target_user_id' => $user->id,
                'target_user_email' => $user->email,
                'roles' => $roles->pluck('name')->all(),
            ], company: $company);
        }

        return $membership;
    }
}
