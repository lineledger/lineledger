<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class ExchangeConnectCodeRequest extends FormRequest
{
    /**
     * The one /api/v1 request without an API key: getting one is its purpose.
     * The code and its verifier are checked by ExchangeConnectCode.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:255'],
            // RFC 7636 §4.1: 43 to 128 unreserved characters.
            'code_verifier' => ['required', 'string', 'regex:/^[A-Za-z0-9\-._~]{43,128}\z/'],
            'redirect_uri' => ['required', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code_verifier.regex' => 'The code_verifier must be 43 to 128 characters from A-Z, a-z, 0-9, "-", ".", "_" and "~".',
        ];
    }
}
