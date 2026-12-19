<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Support\Access\ApiKeyAccess;
use App\Support\Http\CanonicalUrl;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;

/**
 * GET /me: test a key. Any valid key may call it. It answers with the
 * organization the key belongs to, the key's own label, scopes and expiry, and
 * what the key can actually do with each resource once its scopes and its
 * creator's permissions are both applied, so an integration can check a
 * connection before it relies on it. A missing, revoked or expired key gets
 * the same 401 as anywhere else. Nothing identifies the person who made the key.
 *
 * The closing date is the one fact not every key is told. The API keeps it out
 * of its error messages (PeriodLockedException::clientSafeMessage()) and the
 * MCP company profile asks for a scope and a permission before showing it, so
 * here it goes only to a key that can write something, which is the key that
 * needs it. Any other key gets null, as it would with no period closed.
 */
class MeController extends ApiController
{
    public function show(): JsonResponse
    {
        $company = $this->company();

        /** @var CompanyApiKey $key */
        $key = app('current_api_key');
        $access = ApiKeyAccess::for($key, $company);

        $scopes = $key->abilities ?? [];

        return response()->json([
            'data' => [
                'organization' => $this->organization($company, $access->canWrite()),
                'key' => [
                    'label' => $key->label,
                    'last_four' => $key->last_four,
                    'scopes' => $scopes,
                    // No scopes means the scopes limit nothing; `access` below
                    // still applies the creator's permissions.
                    'full_access' => $scopes === [],
                    'expires_at' => self::utc($key->expires_at),
                    'created_at' => self::utc($key->created_at),
                ],
                'access' => $access->resources(),
                'report_access' => $access->reports(),
                'application' => [
                    'version' => (string) config('version.app'),
                    'openapi_url' => CanonicalUrl::route('api.v1.openapi'),
                ],
            ],
        ]);
    }

    /**
     * The same columns the MCP company profile reads, as data rather than prose.
     *
     * @return array<string, mixed>
     */
    private function organization(Company $company, bool $showLockDate): array
    {
        return [
            'name' => $company->name,
            'slug' => $company->slug,
            'country' => $company->jurisdiction->value,
            'region' => filled($company->address_region) ? $company->address_region : null,
            'currency_code' => $company->currency_code,
            'timezone' => $company->timezone ?: 'UTC',
            'fiscal_year_start_month' => (int) $company->fiscal_year_start_month,
            'lock_date' => $showLockDate && filled($company->lock_date) ? CarbonImmutable::parse($company->lock_date)->toDateString() : null,
        ];
    }

    private static function utc(mixed $value): ?string
    {
        return $value instanceof CarbonInterface ? $value->copy()->utc()->toIso8601String() : null;
    }
}
