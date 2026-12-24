<?php

namespace App\Services\Restore;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Resolves the bundle's `users.json` against the target instance's `users`
 * table to produce the old → new user id map used during row transformation.
 *
 * Strategy (locked in the Phase 1 → Phase 2 contract):
 *
 *  1. Lower-case both sides and look up by email. Hits map to the matched
 *     target user's id. Only an account whose address is verified can match:
 *     a match makes the account a member of the copy with the backup's role,
 *     and while REQUIRE_EMAIL_VERIFICATION=false anyone could have registered
 *     an unverified address. The importer matches themselves either way.
 *  2. Misses fall back to `$importingUser->id`, so every old user id has a
 *     destination and no `created_by_user_id` ever ends up null after the
 *     row transformer applies the map.
 *
 * The returned `matches` list powers the UI preview ("3 of 5 users matched
 * by email; the other 2 will be attributed to you").
 *
 * `backup.restore_user_matching` (RESTORE_USER_MATCHING) picks who step 1 may
 * match. 'instance' (default): the importing user and the people who already
 * share an organization with them; anyone on this server when the operator
 * restores, from the command line or as a site admin. 'restorer': only the
 * importing user, by their own email. Either way a member's bundle can't
 * confirm the email or name of someone they don't work with, or make them a
 * member of the copy: everyone else falls back as in step 2, whether or not
 * they have an account.
 */
final class UserRemapBuilder
{
    public const string MATCH_INSTANCE = 'instance';

    public const string MATCH_RESTORER = 'restorer';

    /**
     * With `$matchByEmail` false nobody matches, as on an instance none of the
     * bundle's users have an account on: everyone falls back to the importer.
     *
     * @param  array<int, array{id:int,email:string,name:string}>  $bundleUsers  Decoded users.json payload.
     * @param  bool  $fromConsole  Started from the command line, so by the operator.
     * @return array{
     *     map: array<int, int>,
     *     matches: array<int, array{old_id:int, email:string, name:string, target_user_id:int, match:'email'|'fallback'}>
     * }
     */
    public function build(array $bundleUsers, User $importingUser, bool $matchByEmail = true, bool $fromConsole = false): array
    {
        if ($bundleUsers === []) {
            return ['map' => [], 'matches' => []];
        }

        $loweredEmails = [];
        foreach ($bundleUsers as $bundleUser) {
            $email = $bundleUser['email'] ?? null;

            if (! is_string($email) || $email === '') {
                continue;
            }

            $loweredEmails[] = strtolower($email);
        }

        $loweredEmails = array_values(array_unique($loweredEmails));

        // [lowercased email => user id]
        $lookup = [];

        if ($matchByEmail && $loweredEmails !== [] && self::matchesRestorerOnly()) {
            // No query: nobody but the importer can match, so nothing about
            // any other account on this server is looked up.
            $own = strtolower((string) $importingUser->email);

            if ($own !== '' && in_array($own, $loweredEmails, true)) {
                $lookup[$own] = (int) $importingUser->id;
            }
        } elseif ($matchByEmail && $loweredEmails !== []) {
            $rows = User::query()
                ->whereIn(DB::raw('LOWER(email)'), $loweredEmails)
                ->when(! $fromConsole && ! $importingUser->site_admin, fn ($query) => $query->where(fn ($query) => $query
                    ->whereKey($importingUser->id)
                    ->orWhereHas('companies', fn ($query) => $query->whereIn('companies.id', $importingUser->companies()->pluck('companies.id')))))
                ->where(fn ($query) => $query
                    ->whereNotNull('email_verified_at')
                    ->orWhere('id', $importingUser->id))
                ->get(['id', 'email']);

            foreach ($rows as $row) {
                $lookup[strtolower((string) $row->email)] = (int) $row->id;
            }
        }

        $map = [];
        $matches = [];

        foreach ($bundleUsers as $bundleUser) {
            $oldId = (int) ($bundleUser['id'] ?? 0);
            $email = (string) ($bundleUser['email'] ?? '');
            $name = (string) ($bundleUser['name'] ?? '');

            $hit = $lookup[strtolower($email)] ?? null;

            if ($hit !== null) {
                $map[$oldId] = $hit;
                $matches[] = [
                    'old_id' => $oldId,
                    'email' => $email,
                    'name' => $name,
                    'target_user_id' => $hit,
                    'match' => 'email',
                ];
            } else {
                $map[$oldId] = (int) $importingUser->id;
                $matches[] = [
                    'old_id' => $oldId,
                    'email' => $email,
                    'name' => $name,
                    'target_user_id' => (int) $importingUser->id,
                    'match' => 'fallback',
                ];
            }
        }

        return [
            'map' => $map,
            'matches' => $matches,
        ];
    }

    /**
     * Whether the installation lets a restore match only the importing user.
     * Anything but 'restorer' keeps the default, 'instance'.
     */
    public static function matchesRestorerOnly(): bool
    {
        return config('backup.restore_user_matching', self::MATCH_INSTANCE) === self::MATCH_RESTORER;
    }
}
