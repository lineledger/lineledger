<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\WebhookEndpointStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * A change to a webhook endpoint. Unlike the documents, every field is
 * optional: what is left out stays as it is, so `{"status": "paused"}` pauses
 * an endpoint and `{"status": "active"}` resumes or re-enables it.
 */
class UpdateWebhookEndpointRequest extends FormRequest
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
            'url' => ['sometimes', 'required', 'string', 'max:2048'],
            'description' => ['sometimes', 'nullable', 'string', 'max:255'],
            'events' => ['sometimes', 'array', 'min:1', 'max:200'],
            'events.*' => ['string', 'max:80'],
            'status' => ['sometimes', 'string', Rule::in([WebhookEndpointStatus::Active->value, WebhookEndpointStatus::Paused->value])],
        ];
    }
}
