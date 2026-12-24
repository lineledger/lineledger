<?php

namespace App\Concerns;

use App\Enums\CompanyPermission;
use App\Enums\CompanyRole;
use App\Enums\Section;
use App\Models\Company;
use App\Models\CompanyInvitation;
use App\Models\Membership;
use App\Models\ReportGroup;
use App\Services\Access\PermissionResolver;
use App\Support\Access\PermissionSet;
use App\Support\CompanyPermissions;
use App\Support\Sso\JoinableCompanies;
use App\Support\UserCompany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

trait HasCompanies
{
    /**
     * @return BelongsToMany<Company, $this>
     */
    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'company_members', 'user_id', 'company_id')
            ->withPivot(['role'])
            ->withTimestamps();
    }

    /**
     * @return HasManyThrough<Company, Membership, $this>
     */
    public function ownedCompanies(): HasManyThrough
    {
        return $this->hasManyThrough(
            Company::class,
            Membership::class,
            'user_id',
            'id',
            'id',
            'company_id',
        )->where('company_members.role', CompanyRole::Owner->value);
    }

    /**
     * The organizations this user owns that must be deleted before the account
     * can be, by name: every one not already deleted, since an organization
     * always keeps an Owner. A legacy personal workspace isn't counted — it
     * can't be deleted, so counting it would make the account undeletable.
     *
     * @return Collection<int, Company>
     */
    public function ownedCompaniesBlockingAccountDeletion(): Collection
    {
        return $this->ownedCompanies()
            ->where('companies.is_personal', false)
            ->orderBy('companies.name')
            ->get();
    }

    /**
     * @return HasMany<Membership, $this>
     */
    public function companyMemberships(): HasMany
    {
        return $this->hasMany(Membership::class, 'user_id');
    }

    /**
     * Combined-report groups created by this user.
     *
     * @return HasMany<ReportGroup, $this>
     */
    public function reportGroups(): HasMany
    {
        return $this->hasMany(ReportGroup::class);
    }

    /**
     * The user's most-recently-used company (used as a redirect hint, not for scoping).
     *
     * @return BelongsTo<Company, $this>
     */
    public function currentCompany(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'current_company_id');
    }

    public function personalCompany(): ?Company
    {
        return $this->companies()
            ->where('is_personal', true)
            ->first();
    }

    /**
     * Persist the given company as the user's "current" company (most-recently-used hint).
     */
    public function switchCompany(Company $company): bool
    {
        if (! $this->belongsToCompany($company)) {
            return false;
        }

        // current_company_id is not mass-assignable (tenant pointer); set it directly.
        $this->forceFill(['current_company_id' => $company->id])->save();
        $this->setRelation('currentCompany', $company);

        URL::defaults(['company' => $company->slug]);

        return true;
    }

    /**
     * Invitations waiting for this person: pending, sent to their address, and
     * to organizations they don't already belong to.
     *
     * Only a verified address counts, whatever REQUIRE_EMAIL_VERIFICATION says.
     * Anyone can register any address, so listing invitations by an unproven one
     * would let them join without the code that was emailed to its owner.
     *
     * @return Collection<int, CompanyInvitation>
     */
    public function pendingInvitations(): Collection
    {
        if (! $this->hasVerifiedEmail()) {
            return new Collection;
        }

        return CompanyInvitation::query()
            ->pending()
            ->forEmail((string) $this->email)
            ->whereNotIn('company_id', $this->companies()->pluck('companies.id'))
            ->with(['company', 'inviter'])
            ->oldest()
            ->oldest('id')
            ->get()
            ->toBase();
    }

    /**
     * The route someone who belongs to no organization yet starts on: the
     * invitations waiting for them, so an invited person is never asked to set
     * one up first; then the organizations they may ask to join, which is also
     * where someone who may not set one up learns what to do; or else the
     * welcome wizard.
     */
    public function companylessLandingRoute(): string
    {
        return match (true) {
            $this->pendingInvitations()->isNotEmpty() => 'invitations.index',
            JoinableCompanies::for($this)->isNotEmpty(), $this->cannot('create', Company::class) => 'companies.join',
            default => 'welcome.create-company',
        };
    }

    public function belongsToCompany(Company $company): bool
    {
        return $this->companies()->where('companies.id', $company->id)->exists();
    }

    public function isCurrentCompany(Company $company): bool
    {
        return $this->current_company_id === $company->id;
    }

    public function ownsCompany(Company $company): bool
    {
        return $this->companyRole($company) === CompanyRole::Owner;
    }

    /**
     * This user's membership in the company, or null. Looked up once per
     * request (see PermissionResolver).
     */
    public function companyMembership(Company $company): ?Membership
    {
        return app(PermissionResolver::class)->membership($this, $company);
    }

    /**
     * Everything this user may do in the company.
     */
    public function permissions(Company $company): PermissionSet
    {
        return app(PermissionResolver::class)->for($this, $company);
    }

    public function companyRole(Company $company): ?CompanyRole
    {
        return $this->companyMembership($company)?->role;
    }

    /**
     * Whether the user can open anything in the area (sidebar group).
     */
    public function canAccessSection(Company $company, Section $section): bool
    {
        return $this->permissions($company)->canAccessArea($section);
    }

    /**
     * Alphabetical (case-insensitive) by the name shown in the UI.
     *
     * @return Collection<int, UserCompany>
     */
    public function toUserCompanies(bool $includeCurrent = false): Collection
    {
        return $this->companies()
            ->get()
            ->map(fn (Company $company) => ! $includeCurrent && $this->isCurrentCompany($company) ? null : $this->toUserCompany($company))
            ->filter()
            ->sortBy(fn (UserCompany $company) => Str::lower($company->displayName), SORT_NATURAL)
            ->values();
    }

    public function toUserCompany(Company $company): UserCompany
    {
        $role = $this->companyRole($company);

        return new UserCompany(
            id: $company->id,
            name: $company->name,
            displayName: $company->brandDisplayName(),
            slug: $company->slug,
            isPersonal: $company->is_personal,
            role: $role?->value,
            roleLabel: $role?->label(),
            isCurrent: $this->isCurrentCompany($company),
            canEdit: $this->hasCompanyPermission($company, CompanyPermission::UpdateCompany),
        );
    }

    public function toCompanyPermissions(Company $company): CompanyPermissions
    {
        return new CompanyPermissions(
            canUpdateCompany: $this->hasCompanyPermission($company, CompanyPermission::UpdateCompany),
            canDeleteCompany: $this->hasCompanyPermission($company, CompanyPermission::DeleteCompany),
            canAddMember: $this->hasCompanyPermission($company, CompanyPermission::AddMember),
            canUpdateMember: $this->hasCompanyPermission($company, CompanyPermission::UpdateMember),
            canRemoveMember: $this->hasCompanyPermission($company, CompanyPermission::RemoveMember),
            canCreateInvitation: $this->hasCompanyPermission($company, CompanyPermission::CreateInvitation),
            canCancelInvitation: $this->hasCompanyPermission($company, CompanyPermission::CancelInvitation),
        );
    }

    public function fallbackCompany(?Company $excluding = null): ?Company
    {
        return $this->companies()
            ->when($excluding, fn ($query) => $query->where('companies.id', '!=', $excluding->id))
            ->orderByRaw('LOWER(companies.name)')
            ->first();
    }

    /**
     * Whether the user may manage the organization this way: through the
     * administrative or reserved activity it maps to, or as the Owner. The
     * Owner-only permission (deleting the organization) asks the membership's
     * role, so the Owner keeps it while the organization is read-only.
     */
    public function hasCompanyPermission(Company $company, CompanyPermission $permission): bool
    {
        $requirement = $permission->requirement();

        return $requirement === null
            ? $this->ownsCompany($company)
            : $this->permissions($company)->allows($requirement->activity, $requirement->action);
    }
}
