<?php

namespace App\Http\Requests\API;

use Illuminate\Foundation\Http\FormRequest;

class StoreBulkPlanVisitRequest extends FormRequest
{
    public const MAX_TARGETS = 30;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'tanggal_visit' => ['required', 'date_format:Y-m-d'],
            'schedule_scope' => ['sometimes', 'string', 'in:daily,weekly'],
            'targets' => ['required', 'array', 'min:1', 'max:'.self::MAX_TARGETS],
            'targets.*' => ['required', 'array'],
            'targets.*.type' => ['required', 'string', 'in:outlet,register'],
            'targets.*.id' => ['required', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            'schedule_scope.in' => 'Jenis plan harus harian atau mingguan',
            'tanggal_visit.required' => 'Tanggal visit wajib diisi',
            'tanggal_visit.date_format' => 'Format tanggal tidak valid',
            'targets.required' => 'Minimal pilih 1 target plan visit',
            'targets.array' => 'Format target tidak valid',
            'targets.min' => 'Minimal pilih 1 target plan visit',
            'targets.max' => 'Maksimal '.self::MAX_TARGETS.' target per plan visit',
            'targets.*.required' => 'Format target tidak valid',
            'targets.*.array' => 'Format target tidak valid',
            'targets.*.type.required' => 'Tipe target wajib diisi',
            'targets.*.type.in' => 'Tipe target harus outlet atau register',
            'targets.*.id.required' => 'ID target wajib diisi',
            'targets.*.id.integer' => 'ID target tidak valid',
            'targets.*.id.min' => 'ID target tidak valid',
        ];
    }

    /** 'daily' (default) or 'weekly'; a weekly plan covers the week that contains tanggal_visit. */
    public function scheduleScope(): string
    {
        return $this->input('schedule_scope') === 'weekly' ? 'weekly' : 'daily';
    }
}
