<?php

namespace App\Http\Requests\API;

use App\Support\PlanVisitReportWeek;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Week selection of the weekly Plan Visit report: `week` + `year` (ISO week and
 * ISO week-year; `tahun` is accepted like on GET /planvisit), or any `date`
 * inside the week. Without them the current week is reported.
 */
class PlanVisitReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'week' => ['sometimes', 'integer', 'min:1', 'max:53'],
            'year' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'tahun' => ['sometimes', 'integer', 'min:2000', 'max:2100'],
            'date' => ['sometimes', 'date'],
            'cluster_id' => ['sometimes', 'nullable', 'integer', 'exists:clusters,id'],
            'user_id' => ['sometimes', 'nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'week.min' => 'Minggu harus antara 1 dan 53',
            'week.max' => 'Minggu harus antara 1 dan 53',
            'date.date' => 'Format tanggal tidak valid',
            'cluster_id.exists' => 'Cluster tidak ditemukan',
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->isNotEmpty() || ! $this->filled('week')) {
                    return;
                }

                $year = $this->reportYear() ?? PlanVisitReportWeek::current()->year();

                if (! PlanVisitReportWeek::isValidIso($year, $this->integer('week'))) {
                    $validator->errors()->add('week', "Tahun {$year} tidak memiliki minggu ke-{$this->integer('week')}");
                }
            },
        ];
    }

    public function reportWeek(): PlanVisitReportWeek
    {
        return PlanVisitReportWeek::resolve(
            $this->filled('week') ? $this->integer('week') : null,
            $this->reportYear(),
            $this->filled('date') ? (string) $this->input('date') : null,
        );
    }

    private function reportYear(): ?int
    {
        $year = $this->integer('year') ?: $this->integer('tahun');

        return $year ?: null;
    }
}
