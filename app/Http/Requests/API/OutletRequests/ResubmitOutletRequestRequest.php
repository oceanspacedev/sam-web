<?php

namespace App\Http\Requests\API\OutletRequests;

use Illuminate\Foundation\Http\FormRequest;

class ResubmitOutletRequestRequest extends FormRequest
{
    use ValidatesOutletRequestInput;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'client_request_id' => ['sometimes', 'nullable', 'uuid'],
            ...$this->inputRules(),
        ];
    }
}
