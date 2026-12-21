<?php

namespace App\Http\Requests\API\OutletRequests;

use App\Services\OutletRequests\OutletRequestEngine;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecideOutletRequestRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('action'))) {
            $this->merge(['action' => strtoupper(trim($this->input('action')))]);
        }
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', Rule::in(OutletRequestEngine::ACTIONS)],
            'reason' => [Rule::requiredIf(in_array($this->input('action'), ['REJECT', 'REVISE', 'REDIRECT', 'DUPLICATE'], true)), 'nullable', 'string', 'max:2000'],
            'step_id' => ['nullable', 'integer'],
            'kode_outlet' => ['nullable', 'string', 'max:100', 'regex:/^\S+$/'],
            'limit' => ['nullable', 'integer', 'min:0'],
            'outlet_id' => ['nullable', 'integer'],
            'outlet_detail_id' => ['nullable', 'integer'],
            'type' => ['nullable', 'string'],
            'payload' => ['nullable', 'array'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'action.in' => 'Aksi tidak dikenal.',
            'reason.required' => 'Alasan wajib diisi.',
            'kode_outlet.regex' => 'Kode outlet tidak boleh mengandung spasi.',
            'limit.min' => 'Limit minimal 0.',
        ];
    }
}
