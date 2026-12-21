<?php

namespace App\Services\OutletRequests;

use App\Enums\LimitMode;
use App\Enums\OperationalStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Cluster;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\Region;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * What each request type may propose, and the target states it may start
 * from. The same checks run at submission and again at final approval.
 */
class OutletRequestProposal
{
    private const LATLONG = 'regex:/^-?\d+(\.\d+)?,\s*-?\d+(\.\d+)?$/';

    /** Register fields a NOO correction may change. */
    public const NOO_FIELDS = ['nama_outlet', 'alamat_outlet', 'nama_pemilik_outlet', 'nomer_tlp_outlet', 'distric', 'latlong'];

    /**
     * Validated corrections of a NOO's register data. Other keys are ignored.
     *
     * @return array<string, mixed>
     */
    public function nooCorrection(array $payload): array
    {
        $rules = [
            'nama_outlet' => ['sometimes', 'string', 'max:255'],
            'alamat_outlet' => ['sometimes', 'string', 'max:2000'],
            'nama_pemilik_outlet' => ['sometimes', 'string', 'max:255'],
            'nomer_tlp_outlet' => ['sometimes', 'string', 'max:50'],
            'distric' => ['sometimes', 'string', 'max:255'],
            'latlong' => ['sometimes', 'string', self::LATLONG],
        ];

        return Arr::only(Validator::make($payload, $rules, $this->messages())->validate(), self::NOO_FIELDS);
    }

    /**
     * Validated proposal: only the keys the type accepts, staged media merged in.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $media  staged media paths by column
     * @return array<string, mixed>
     */
    public function normalize(OutletRequestType $type, Outlet $outlet, ?OutletDetail $detail, array $payload, array $media, bool $draft): array
    {
        $rules = $this->rules($type, $outlet, $draft);
        $validated = Validator::make($payload, $rules, $this->messages())->validate();
        $proposal = Arr::only($validated, array_keys($rules));

        $proposal = [...$proposal, ...Arr::only($media, $type->mediaFields())];

        if ($type->carriesDetailData()) {
            $this->assertRegionInDivision($outlet, $proposal);
        }

        // A correction carries only what differs from the current data; new files always count.
        $current = match ($type) {
            OutletRequestType::UpdateDetail => $detail,
            OutletRequestType::UpdateProfile => $outlet,
            default => null,
        };

        if ($current) {
            $placement = Arr::only($proposal, ['region_id', 'cluster_id']);
            $proposal = array_filter(
                $proposal,
                fn ($value, string $field) => in_array($field, $type->mediaFields(), true) || $this->differs($current->getAttribute($field), $value),
                ARRAY_FILTER_USE_BOTH,
            );

            // A new region or cluster is kept as the full pair, so the destination is always known.
            if (isset($proposal['region_id']) || isset($proposal['cluster_id'])) {
                $proposal = [...$proposal, ...$placement];
            }
        }

        if ($type === OutletRequestType::ReopenOutlet && isset($proposal['detail_ids'])) {
            $proposal['detail_ids'] = array_values(array_unique(array_map('intval', $proposal['detail_ids'])));
            $foreign = array_diff($proposal['detail_ids'], $outlet->details->pluck('id')->all());

            if ($foreign !== []) {
                throw ValidationException::withMessages(['payload.detail_ids' => 'Titik yang dipilih bukan milik outlet ini.']);
            }
        }

        if ($type === OutletRequestType::UpdateLimit && isset($proposal['detail_limits'])) {
            $foreign = array_diff(array_map('intval', array_keys($proposal['detail_limits'])), $outlet->details->pluck('id')->all());

            if ($foreign !== []) {
                throw ValidationException::withMessages(['payload.detail_limits' => 'Limit hanya untuk titik milik outlet ini.']);
            }
        }

        if (! $draft && in_array($type, [OutletRequestType::UpdateDetail, OutletRequestType::UpdateProfile], true) && $proposal === []) {
            throw OutletRequestRuleException::because('no_change', 'Tidak ada data yang berubah dari data saat ini.');
        }

        return $proposal;
    }

    /**
     * The target must be in a state the type can change. Runs again at final
     * approval, so a request does not apply to a point that changed meanwhile.
     */
    public function assertTargetAllows(OutletRequestType $type, Outlet $outlet, ?OutletDetail $detail, array $payload): void
    {
        if ($outlet->trashed()) {
            throw OutletRequestRuleException::because('outlet_deleted', 'Outlet sudah dihapus.');
        }

        if ($type->targetsDetail() && ($detail === null || (int) $detail->outlet_id !== (int) $outlet->id)) {
            throw OutletRequestRuleException::because('detail_required', 'Pilih titik milik outlet ini.');
        }

        $master = $outlet->operational_status ?? OperationalStatus::Active;
        $point = $detail?->operational_status;

        $refusal = match ($type) {
            OutletRequestType::Noo => null,
            OutletRequestType::AddDetail => $master !== OperationalStatus::Active
                ? ['outlet_closed', 'Outlet sedang tutup. Ajukan Buka Kembali Outlet terlebih dahulu.'] : null,
            OutletRequestType::MoveDetail, OutletRequestType::UpdateDetail => match (true) {
                $master === OperationalStatus::Closed => ['outlet_closed', 'Outlet sudah tutup permanen.'],
                $point === OperationalStatus::Closed => ['detail_closed', 'Titik sudah tutup permanen. Ajukan Buka Kembali bila beroperasi lagi.'],
                default => null,
            },
            OutletRequestType::CloseDetail => match (true) {
                $point === OperationalStatus::Closed => ['detail_closed', 'Titik sudah tutup permanen.'],
                $point === OperationalStatus::TemporarilyClosed && ($payload['closure_type'] ?? null) === 'TEMPORARY' => ['detail_closed', 'Titik sudah tutup sementara.'],
                $point === OperationalStatus::Active && $this->isLastActiveDetail($outlet, $detail) => [
                    'last_active_detail',
                    'Ini titik aktif terakhir outlet. Ajukan Tutup Seluruh Outlet (sementara atau permanen), atau Pindah Toko bila hanya pindah alamat.',
                ],
                default => null,
            },
            OutletRequestType::CloseOutlet => match (true) {
                $master === OperationalStatus::Closed => ['outlet_closed', 'Outlet sudah tutup permanen.'],
                $master === OperationalStatus::TemporarilyClosed && ($payload['closure_type'] ?? null) === 'TEMPORARY' => ['outlet_closed', 'Outlet sudah tutup sementara.'],
                default => null,
            },
            OutletRequestType::ReopenDetail => match (true) {
                $point === OperationalStatus::Active => ['detail_active', 'Titik sudah aktif.'],
                $master !== OperationalStatus::Active => ['outlet_closed', 'Outlet sedang tutup. Ajukan Buka Kembali Outlet dan pilih titik yang aktif.'],
                default => null,
            },
            OutletRequestType::ReopenOutlet => $master === OperationalStatus::Active
                ? ['outlet_active', 'Outlet sudah aktif. Ajukan Buka Kembali Titik untuk titik yang tutup.'] : null,
            OutletRequestType::UpdateProfile, OutletRequestType::UpdateLimit => $master === OperationalStatus::Closed
                ? ['outlet_closed', 'Outlet sudah tutup permanen.'] : null,
        };

        if ($refusal !== null) {
            throw OutletRequestRuleException::because($refusal[0], $refusal[1]);
        }
    }

    /**
     * Counts every active point of the customer, not only those the requester
     * can see, from $outlet->details: at final approval those are the rows the
     * engine read with FOR UPDATE, never an older snapshot.
     */
    public function isLastActiveDetail(Outlet $outlet, OutletDetail $detail): bool
    {
        return $outlet->details
            ->where('id', '!=', $detail->id)
            ->where('operational_status', OperationalStatus::Active)
            ->isEmpty();
    }

    /** @return array<string, list<mixed>> */
    private function rules(OutletRequestType $type, Outlet $outlet, bool $draft): array
    {
        $required = $draft ? 'nullable' : 'required';
        $perDetail = $outlet->limit_mode === LimitMode::PerDetail;
        $point = [
            'name' => ['sometimes', 'string', 'max:255'],
            'alamat_outlet' => ['sometimes', 'string', 'max:2000'],
            'distric' => ['sometimes', 'string', 'max:255'],
            'latlong' => ['sometimes', 'string', self::LATLONG],
            'radius' => ['sometimes', 'nullable', 'integer', 'min:10', 'max:5000'],
            // Region and cluster move together: one without the other is refused.
            'region_id' => ['required_with:cluster_id', 'integer', 'exists:regions,id'],
            'cluster_id' => ['required_with:region_id', 'integer', 'exists:clusters,id'],
        ];
        $closure = [
            'closure_type' => [$required, 'string', 'in:TEMPORARY,PERMANENT'],
            'reopen_on' => ['nullable', 'date_format:Y-m-d', 'after:today', 'prohibited_unless:closure_type,TEMPORARY'],
        ];

        return match ($type) {
            OutletRequestType::Noo => [],
            OutletRequestType::AddDetail => [
                ...$point,
                'name' => [$required, 'string', 'max:255'],
                'alamat_outlet' => [$required, 'string', 'max:2000'],
                'distric' => [$required, 'string', 'max:255'],
                'latlong' => [$required, 'string', self::LATLONG],
                'region_id' => [$required, 'integer', 'exists:regions,id'],
                'cluster_id' => [$required, 'integer', 'exists:clusters,id'],
                'limit' => [$perDetail && ! $draft ? 'required' : 'nullable', 'integer', 'min:0'],
            ],
            OutletRequestType::MoveDetail => [
                ...$point,
                'alamat_outlet' => [$required, 'string', 'max:2000'],
                'distric' => [$required, 'string', 'max:255'],
                'latlong' => [$required, 'string', self::LATLONG],
            ],
            OutletRequestType::UpdateDetail => $point,
            OutletRequestType::CloseDetail, OutletRequestType::CloseOutlet => $closure,
            OutletRequestType::ReopenDetail => [],
            OutletRequestType::ReopenOutlet => [
                'detail_ids' => [$required, 'array', 'min:1'],
                'detail_ids.*' => ['integer'],
            ],
            OutletRequestType::UpdateProfile => [
                'nama_outlet' => ['sometimes', 'string', 'max:255'],
                'nama_pemilik_outlet' => ['sometimes', 'nullable', 'string', 'max:255'],
                'nomer_tlp_outlet' => ['sometimes', 'nullable', 'string', 'max:50'],
            ],
            OutletRequestType::UpdateLimit => [
                'limit_mode' => [$required, 'string', 'in:SHARED,PER_DETAIL'],
                'limit' => [$draft ? 'nullable' : 'required_if:limit_mode,SHARED', 'nullable', 'integer', 'min:0'],
                'detail_limits' => [$draft ? 'nullable' : 'required_if:limit_mode,PER_DETAIL', 'nullable', 'array'],
                'detail_limits.*' => ['integer', 'min:0'],
            ],
        };
    }

    private function assertRegionInDivision(Outlet $outlet, array $proposal): void
    {
        if (! isset($proposal['region_id'], $proposal['cluster_id'])) {
            return;
        }

        $region = Region::query()->find($proposal['region_id']);
        $cluster = Cluster::query()->find($proposal['cluster_id']);

        if ((int) $region?->divisi_id !== (int) $outlet->divisi_id) {
            throw ValidationException::withMessages(['payload.region_id' => 'Region harus berada di divisi outlet.']);
        }

        if ((int) $cluster?->region_id !== (int) $region->id) {
            throw ValidationException::withMessages(['payload.cluster_id' => 'Cluster harus berada di region yang dipilih.']);
        }
    }

    private function differs(mixed $current, mixed $proposed): bool
    {
        return trim((string) $current) !== trim((string) $proposed);
    }

    /** @return array<string, string> */
    private function messages(): array
    {
        return [
            'latlong.regex' => 'Format lokasi tidak valid (gunakan format: latitude,longitude)',
            'reopen_on.after' => 'Perkiraan buka harus setelah hari ini',
            'reopen_on.prohibited_unless' => 'Perkiraan buka hanya untuk tutup sementara',
            'closure_type.in' => 'Jenis penutupan harus TEMPORARY atau PERMANENT',
        ];
    }
}
