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
            ...$this->inputRules(),
            // A NOO correction may replace the identity photo of its register.
            'poto_ktp' => ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:10240'],
        ];
    }
}
