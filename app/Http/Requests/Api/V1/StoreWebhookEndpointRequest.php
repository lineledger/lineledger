<?php

namespace App\Http\Requests\Api\V1;

use App\Actions\Webhooks\SaveWebhookEndpoint;
use App\Enums\WebhookEndpointStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The shape of a new webhook endpoint. Whether the address may be called and
 * whether each event exists is decided by {@see SaveWebhookEndpoint}, the same
 * for the web app.
 */
class StoreWebhookEndpointRequest extends FormRequest
{
    use AcceptsMetadata;

    public function authorize(): bool
    {
        return app()->bound('current_api_key');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'url' => ['required', 'string', 'max:2048'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'events' => ['sometimes', 'array', 'min:1', 'max:200'],
            'events.*' => ['string', 'max:80'],
            'status' => ['sometimes', 'string', Rule::in([WebhookEndpointStatus::Active->value, WebhookEndpointStatus::Paused->value])],
        ];
    }
}
