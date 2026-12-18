<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Company;
use App\Models\CompanyApiKey;
use App\Support\Http\CanonicalUrl;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The answer to a connect code: the new key, shown this once, with what an
 * app needs to start calling the API for the organization it now belongs to.
 *
 * @property array{key: CompanyApiKey, plaintext: string, company: Company} $resource
 */
class ConnectTokenResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $key = $this->resource['key'];
        $company = $this->resource['company'];

        return [
            'api_key' => $this->resource['plaintext'],
            // Named as GET /me names them.
            'key' => [
                'label' => $key->label,
                'last_four' => $key->last_four,
                'scopes' => $key->abilities ?? [],
                'expires_at' => $key->expires_at?->toIso8601String(),
            ],
            'organization' => [
                'name' => $company->name,
                'slug' => $company->slug,
                'country' => $company->address_country,
                'currency_code' => $company->currency_code,
                'timezone' => $company->timezone,
            ],
            // On APP_URL, never the request's host: the app stores it.
            'api_base_url' => CanonicalUrl::to('/api/v1'),
        ];
    }
}
