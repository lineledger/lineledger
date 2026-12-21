<?php

namespace App\Services\Backup;

use App\Models\Company;
use Carbon\CarbonInterface;
use Illuminate\Encryption\Encrypter;

/**
 * Marks a backup with the organization and the installation it was made on, so
 * that a restore can tell whether the original is right here. Only this
 * installation can make or check the mark (an HMAC with its APP_KEY), so a
 * bundle written by hand can't use it to ask about somebody's organization.
 */
final class OriginSeal
{
    public static function of(Company $company): ?string
    {
        return $company->created_at === null
            ? null
            : self::sign((int) $company->id, $company->created_at, self::keys()[0]);
    }

    /**
     * The organization on this installation a backup was made from, when its
     * seal proves it was and the organization is still here.
     */
    public static function original(mixed $seal, int $companyId, CarbonInterface $createdAt): ?Company
    {
        if (! is_string($seal)) {
            return null;
        }

        foreach (self::keys() as $key) {
            if (hash_equals(self::sign($companyId, $createdAt, $key), $seal)) {
                $company = Company::query()->find($companyId);

                return $company?->created_at?->getTimestamp() === $createdAt->getTimestamp() ? $company : null;
            }
        }

        return null;
    }

    private static function sign(int $companyId, CarbonInterface $createdAt, string $key): string
    {
        return hash_hmac('sha256', "backup-origin:{$companyId}:{$createdAt->getTimestamp()}", $key);
    }

    /**
     * The current key first, then the ones it replaced (APP_PREVIOUS_KEYS).
     *
     * @return non-empty-list<string>
     */
    private static function keys(): array
    {
        return app(Encrypter::class)->getAllKeys();
    }
}
