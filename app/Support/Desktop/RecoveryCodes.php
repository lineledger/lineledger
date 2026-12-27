<?php

namespace App\Support\Desktop;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The desktop edition's way back in after a lost password: one code per
 * person, shown once and used once.
 *
 * A code carries 100 random bits, too many to guess, so a plain SHA-256 is
 * enough to store it and lets the code alone say whose account it opens.
 */
final class RecoveryCodes
{
    /** Crockford's base 32: no I, L, O or U to misread. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    private const GROUPS = 5;

    private const GROUP_LENGTH = 4;

    public static function generate(): string
    {
        $groups = [];

        for ($group = 0; $group < self::GROUPS; $group++) {
            $groups[] = implode('', array_map(
                fn (): string => self::ALPHABET[random_int(0, 31)],
                range(1, self::GROUP_LENGTH),
            ));
        }

        return implode('-', $groups);
    }

    public static function existsFor(User $user): bool
    {
        return DB::table('desktop_recovery_codes')->where('user_id', $user->getKey())->exists();
    }

    /** Replaces the person's code: an older one stops working. */
    public static function save(User $user, #[\SensitiveParameter] string $code): void
    {
        DB::table('desktop_recovery_codes')->updateOrInsert(
            ['user_id' => $user->getKey()],
            ['code_hash' => self::hash($code), 'created_at' => now()],
        );
    }

    public static function userFor(#[\SensitiveParameter] string $code): ?User
    {
        $id = DB::table('desktop_recovery_codes')->where('code_hash', self::hash($code))->value('user_id');

        return $id === null ? null : User::query()->find($id);
    }

    public static function forget(User $user): void
    {
        DB::table('desktop_recovery_codes')->where('user_id', $user->getKey())->delete();
    }

    /** However it was typed: any case or spacing, and the letters people mistake for digits. */
    private static function hash(#[\SensitiveParameter] string $code): string
    {
        $typed = strtr(strtoupper($code), ['O' => '0', 'I' => '1', 'L' => '1']);

        return hash('sha256', (string) preg_replace('/[^0-9A-Z]/', '', $typed));
    }
}
