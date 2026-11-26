<?php

namespace App\Http\Requests\API;

/**
 * Team report: the week selection plus the optional `cluster_id` and `user_id` filters.
 */
class PlanVisitTeamReportRequest extends PlanVisitReportRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            // An empty value means "no filter"; zero and negative ids are rejected.
            'cluster_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:clusters,id'],
            'user_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ];
    }

    public function messages(): array
    {
        return [
            ...parent::messages(),
            'cluster_id.exists' => 'Cluster tidak ditemukan',
            'cluster_id.min' => 'Cluster tidak valid',
            'user_id.min' => 'User tidak valid',
        ];
    }

    public function clusterId(): ?int
    {
        return $this->filled('cluster_id') ? $this->integer('cluster_id') : null;
    }

    public function userId(): ?int
    {
        return $this->filled('user_id') ? $this->integer('user_id') : null;
    }
}
