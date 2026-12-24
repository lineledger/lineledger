<?php

namespace App\Support\Access;

use App\Enums\Activity;
use App\Enums\PermissionAction;
use App\Enums\SensitiveFeature;
use App\Models\CompanyApiKey;
use App\Models\Contact;
use App\Models\PortalLoginLink;
use App\Models\User;
use App\Notifications\Portal\PortalEmailChangedNotification;
use App\Support\Security\SensitiveFeatureGate;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * A contact's email address is what signs them in to a portal: the customer
 * portal (their invoices) or the employee one (pay statements, tax slips with
 * the full SIN). Whoever can change it, or merge the contact into another, can
 * become that person, so both need Modify on every area the contact signs in
 * through, whichever page or API route the change comes from. An API key needs its own write scope for
 * those areas too, on top of what its creator may do.
 */
final class ContactSignIn
{
    /**
     * Refuse the change unless the signed-in member (or the API key's creator)
     * may make it. Work nobody is signed in for (a console command, an import,
     * the portal's own profile page) isn't limited.
     *
     * @throws ValidationException keyed to `$field`
     */
    public static function ensureMayChangeEmail(Contact $contact, ?string $email, string $field = 'email'): void
    {
        if (self::normalize($email) === self::normalize($contact->getRawOriginal('email')) || self::mayManage($contact)) {
            return;
        }

        throw ValidationException::withMessages([
            $field => __('This person also signs in to a portal outside your role. Ask someone who can edit that record to change the email address.'),
        ]);
    }

    /**
     * @throws ValidationException
     */
    public static function ensureMayMerge(Contact $loser, Contact $survivor): void
    {
        if (self::mayManage($loser) && self::mayManage($survivor)) {
            return;
        }

        throw ValidationException::withMessages([
            'merge' => __('One of these people also signs in to a portal outside your role. Ask someone who can edit that record to merge them.'),
        ]);
    }

    /**
     * Making an employee a customer puts them on the customer pages, where
     * another area's staff email them sign-in links, so it takes the same
     * permission as editing the employee.
     *
     * @throws ValidationException keyed to `$field`
     */
    public static function ensureMayBecomeCustomer(Contact $contact, string $field = 'contact_id'): void
    {
        if ($contact->is_customer || ! $contact->is_employee || self::mayModify($contact, Activity::Employees)) {
            return;
        }

        throw ValidationException::withMessages([
            $field => __('This person is an employee and not a customer yet. Ask someone who can edit employees to add them.'),
        ]);
    }

    /**
     * The address has changed: open portal sessions end by themselves
     * (PortalSession), what could sign in with the old one no longer
     * does, and an employee hears about it there.
     */
    public static function emailChanged(Contact $contact, ?string $previous): void
    {
        PortalLoginLink::withoutGlobalScopes()
            ->where('company_id', $contact->company_id)
            ->where('contact_id', $contact->getKey())
            ->whereNull('used_at')
            ->delete();

        if (blank($previous) || ! $contact->is_employee || ! $contact->payrollProfile()->withoutGlobalScopes()->where('is_active', true)->exists()) {
            return;
        }

        $company = $contact->company;

        if ($company !== null && app(SensitiveFeatureGate::class)->allows(SensitiveFeature::CustomerEmail, $company)) {
            Notification::route('mail', [$previous])->notify(
                (new PortalEmailChangedNotification($company))->locale($contact->preferredLocale())->afterCommit(),
            );
        }
    }

    private static function mayManage(Contact $contact): bool
    {
        $areas = array_filter([
            $contact->getRawOriginal('is_customer') ? Activity::Customers : null,
            $contact->getRawOriginal('is_employee') ? Activity::Employees : null,
        ]);

        return array_all($areas, fn (Activity $activity): bool => self::mayModify($contact, $activity));
    }

    /**
     * Whether whoever is acting may modify the area: the key's own scope when
     * the request came with one, and the member's or key creator's permissions.
     */
    private static function mayModify(Contact $contact, Activity $activity): bool
    {
        $key = app()->bound('current_api_key') ? app('current_api_key') : null;

        if ($key instanceof CompanyApiKey && ! $key->hasAbility($activity === Activity::Employees ? 'employees:write' : 'customers:write')) {
            return false;
        }

        $permissions = self::actor($contact);

        return $permissions === null || $permissions->allows($activity, PermissionAction::Modify);
    }

    private static function actor(Contact $contact): ?PermissionSet
    {
        if (app()->bound(ApiViewer::BINDING)) {
            $permissions = app(ApiViewer::BINDING);

            return $permissions instanceof PermissionSet ? $permissions : PermissionSet::none();
        }

        $user = Auth::guard('web')->user();

        return $user instanceof User && $contact->company !== null ? $user->permissions($contact->company) : null;
    }

    private static function normalize(?string $email): string
    {
        return mb_strtolower(trim((string) $email));
    }
}
