<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest;

class StorePlanVisitRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tanggal_visit' => [
                'required',
                'date',
            ],
            'schedule_scope' => ['sometimes', 'string', 'in:daily,weekly'],
            'outlet_id' => ['nullable', 'integer', 'exists:outlets,id', 'required_without:register_id', 'prohibited_if:register_id,*'],
            'register_id' => ['nullable', 'integer', 'exists:registers,id', 'required_without:outlet_id', 'prohibited_if:outlet_id,*'],
        ];
    }

    public function messages(): array
    {
        return [
            'schedule_scope.in' => 'Jenis plan harus harian atau mingguan',
            'tanggal_visit.required' => 'Tanggal visit wajib diisi',
            'tanggal_visit.date' => 'Format tanggal tidak valid',
            'outlet_id.required_without' => 'Outlet atau Register wajib dipilih',
            'outlet_id.exists' => 'Outlet tidak ditemukan',
            'register_id.required_without' => 'Outlet atau Register wajib dipilih',
            'register_id.exists' => 'Register tidak ditemukan',
        ];
    }

    /** 'daily' (default) or 'weekly'; a weekly plan covers the week that contains tanggal_visit. */
    public function scheduleScope(): string
    {
        return $this->input('schedule_scope') === 'weekly' ? 'weekly' : 'daily';
    }
}
