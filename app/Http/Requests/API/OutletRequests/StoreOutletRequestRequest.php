<?php

namespace App\Http\Requests\API\OutletRequests;

use App\Enums\OutletRequestType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOutletRequestRequest extends FormRequest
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
            'type' => ['required', 'string', Rule::enum(OutletRequestType::class)],
            'outlet_id' => ['required', 'integer'],
            'outlet_detail_id' => ['nullable', 'integer'],
            'client_request_id' => ['required', 'uuid'],
            'observation_id' => ['nullable', 'integer'],
            'source_request_id' => ['nullable', 'integer'],
            ...$this->inputRules(),
        ];
    }
}
