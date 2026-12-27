<?php

namespace App\Services\OutletRequests;

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\Cluster;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Region;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class OutletRequestProposal
{
    private const LATLONG = 'regex:/^-?\d+(\.\d+)?,\s*-?\d+(\.\d+)?$/';

    /** Data a sales may complete without approval while the outlet has none. A set value only changes by approval. */
    private const COMPLETABLE_FIELDS = [
        'alamat_outlet', 'distric', 'latlong', 'nama_pemilik_outlet', 'nomer_tlp_outlet', ...OutletRequestType::FILE_FIELDS,
    ];

    /** What a new point is submitted with. The approver judges it on these, after the first visits. */
    private const NEW_PLACE_MEDIA = [
        'poto_shop_sign' => 'Foto shop sign',
        'poto_depan' => 'Foto depan',
        'poto_kiri' => 'Foto kiri',
        'poto_kanan' => 'Foto kanan',
        'video' => 'Video toko',
    ];

    /** Two GPS readings of one place, taken with a phone, differ less than this. */
    private const SAME_PLACE_METERS = 50;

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
        $rules = $this->rules($type, $draft);
        $validated = Validator::make($payload, $rules, $this->messages())->validate();
        $proposal = Arr::only($validated, array_keys($rules));

        $proposal = [...$proposal, ...Arr::only($media, $type->mediaFields())];

        if ($type->carriesDetailData()) {
            $this->assertRegionInDivision($outlet, $proposal);
        }

        $current = $this->corrected($type, $outlet, $detail);

        if ($current) {
            $placement = Arr::only($proposal, ['region_id', 'cluster_id']);
            $proposal = array_filter(
                $proposal,
                fn ($value, string $field) => in_array($field, $type->mediaFields(), true) || $this->differs($current->getAttribute($field), $value),
                ARRAY_FILTER_USE_BOTH,
            );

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

        if (! $draft && in_array($type, [OutletRequestType::UpdateDetail, OutletRequestType::UpdateProfile], true) && $proposal === []) {
            throw OutletRequestRuleException::because('no_change', 'Tidak ada data yang berubah dari data saat ini.');
        }

        return $proposal;
    }

    /**
     * The part of a proposal that completes missing data of its target. A move
     * completes only photos: its address and GPS are those of another place.
     *
     * @param  array<string, mixed>  $proposal
     * @return array<string, mixed>
     */
    public function completions(OutletRequestType $type, Outlet $outlet, ?OutletDetail $detail, array $proposal): array
    {
        $isMove = $type === OutletRequestType::MoveDetail;
        $current = $isMove ? $detail : $this->corrected($type, $outlet, $detail);
        $fields = $isMove ? OutletRequestType::MEDIA_FIELDS : self::COMPLETABLE_FIELDS;

        return $current === null ? [] : array_filter(
            $proposal,
            fn (mixed $value, string $field): bool => in_array($field, $fields, true)
                && filled($value)
                && $this->isMissing($field, $current->getAttribute($field)),
            ARRAY_FILTER_USE_BOTH,
        );
    }

    public function ownerDataIsMissing(Outlet $outlet): bool
    {
        return collect([...OutletRequestType::PROFILE_FIELDS, ...OutletRequestType::PROFILE_MEDIA_FIELDS])
            ->contains(fn (string $field): bool => $this->isMissing($field, $outlet->getAttribute($field)));
    }

    /** @param  array<string, mixed>  $proposal */
    public function assertNewPlaceHasMedia(OutletRequestType $type, array $proposal): void
    {
        $place = $type === OutletRequestType::MoveDetail ? 'alamat baru' : 'gerai baru';
        $missing = array_filter(self::NEW_PLACE_MEDIA, fn (string $field): bool => blank($proposal[$field] ?? null), ARRAY_FILTER_USE_KEY);

        if ($missing !== []) {
            throw ValidationException::withMessages(array_map(fn (string $label): string => "{$label} wajib diisi untuk {$place}.", $missing));
        }
    }

    /**
     * Whether an undecided request for the same target already asks for all of
     * this. A photo taken again of a photo still waiting counts as the same.
     *
     * @param  array<string, mixed>  $proposal
     */
    public function repeats(OutletRequest $undecided, array $proposal): bool
    {
        $type = $undecided->type;

        if ($type === OutletRequestType::ManualVisit) {
            return false; // One per person per day: {@see ManualVisits::assertPossible()}
        }

        if (! $type->carriesDetailData() && $type !== OutletRequestType::UpdateProfile) {
            return true;
        }

        $fields = $type === OutletRequestType::AddDetail ? ['name', 'latlong'] : array_keys($proposal);

        return Arr::has($undecided->payload ?? [], $fields)
            && collect($fields)->every(fn (string $field): bool => $this->sameValue($field, $undecided->payload[$field], $proposal[$field] ?? null));
    }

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
                $type === OutletRequestType::MoveDetail && $detail->undecidedSource() !== null => [
                    'detail_pending',
                    'Gerai ini masih menunggu persetujuan. Batalkan pengajuannya, lalu ajukan ulang dengan alamat yang baru.',
                ],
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
                $this->wasTurnedDown($detail) => ['detail_rejected', 'Pengajuan gerai ini tidak disetujui. Ajukan ulang Tambah Titik.'],
                $point === OperationalStatus::Active => ['detail_active', 'Titik sudah aktif.'],
                $master !== OperationalStatus::Active => ['outlet_closed', 'Outlet sedang tutup. Ajukan Buka Kembali Outlet dan pilih titik yang aktif.'],
                default => null,
            },
            OutletRequestType::ReopenOutlet => match (true) {
                $master === OperationalStatus::Active => ['outlet_active', 'Outlet sudah aktif. Ajukan Buka Kembali Titik untuk titik yang tutup.'],
                $outlet->details->whereIn('id', $payload['detail_ids'] ?? [])->contains(fn (OutletDetail $chosen): bool => $this->wasTurnedDown($chosen)) => [
                    'detail_rejected',
                    'Ada gerai pilihan yang pengajuannya tidak disetujui. Ajukan ulang Tambah Titik setelah outlet dibuka.',
                ],
                default => null,
            },
            OutletRequestType::UpdateProfile => $master === OperationalStatus::Closed
                ? ['outlet_closed', 'Outlet sudah tutup permanen.'] : null,
            // The visit was made before, whatever happened to the outlet since.
            OutletRequestType::ManualVisit => null,
            OutletRequestType::ResetDetail => match (true) {
                $master === OperationalStatus::Closed => ['outlet_closed', 'Outlet sudah tutup permanen.'],
                $point === OperationalStatus::Closed => ['detail_closed', 'Titik sudah tutup permanen.'],
                default => null,
            },
        };

        if ($refusal !== null) {
            throw OutletRequestRuleException::because($refusal[0], $refusal[1]);
        }
    }

    /** A point still waiting for approval may yet be turned down, so it never keeps an outlet open on its own. */
    public function isLastActiveDetail(Outlet $outlet, OutletDetail $detail): bool
    {
        return ! $outlet->details->contains(fn (OutletDetail $other): bool => (int) $other->id !== (int) $detail->id
            && $other->isActive()
            && $other->approvalStatus() === null);
    }

    private function wasTurnedDown(OutletDetail $detail): bool
    {
        return in_array($detail->approvalStatus(), [OutletRequestStatus::Rejected, OutletRequestStatus::Cancelled], true);
    }

    /** The record whose set values a correction replaces; null for types that are no correction. */
    private function corrected(OutletRequestType $type, Outlet $outlet, ?OutletDetail $detail): Outlet|OutletDetail|null
    {
        return match ($type) {
            OutletRequestType::UpdateDetail => $detail,
            OutletRequestType::UpdateProfile => $outlet,
            default => null,
        };
    }

    private function isMissing(string $field, mixed $value): bool
    {
        return in_array(trim((string) $value), ['', '-', '0'], true)
            || ($field === 'latlong' && OutletDetail::parseLatlong($value) === null);
    }

    private function sameValue(string $field, mixed $asked, mixed $proposed): bool
    {
        if (blank($asked) || blank($proposed)) {
            return blank($asked) && blank($proposed);
        }

        if (in_array($field, OutletRequestType::FILE_FIELDS, true)) {
            return true;
        }

        if ($field === 'latlong') {
            $places = array_filter([OutletDetail::parseLatlong($asked), OutletDetail::parseLatlong($proposed)]);

            return count($places) === 2 && OutletDetail::distanceMeters(...$places) <= self::SAME_PLACE_METERS;
        }

        return mb_strtolower(trim((string) $asked)) === mb_strtolower(trim((string) $proposed));
    }

    /** @return array<string, list<mixed>> */
    private function rules(OutletRequestType $type, bool $draft): array
    {
        $required = $draft ? 'nullable' : 'required';
        $point = [
            'name' => ['sometimes', 'string', 'max:255'],
            'alamat_outlet' => ['sometimes', 'string', 'max:2000'],
            'distric' => ['sometimes', 'string', 'max:255'],
            'latlong' => ['sometimes', 'string', self::LATLONG],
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
            OutletRequestType::ManualVisit => [
                'visit_date' => [$required, 'date_format:Y-m-d'],
                'check_in_time' => [$required, 'date_format:H:i'],
                'check_out_time' => [$required, 'date_format:H:i', 'after:check_in_time'],
                'utc_offset' => ['sometimes', 'integer', 'between:-720,840'],
                'laporan_visit' => [$required, 'string', 'max:3000'],
                'transaksi' => [$required, 'string', 'in:YES,NO'],
            ],
            OutletRequestType::ResetDetail => [
                'with_owner' => ['sometimes', 'boolean'],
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
            'visit_date.*' => 'Tanggal kunjungan wajib diisi',
            'check_in_time.*' => 'Jam datang wajib diisi',
            'check_out_time.after' => 'Jam pulang harus setelah jam datang',
            'check_out_time.*' => 'Jam pulang wajib diisi',
            'laporan_visit.required' => 'Laporan visit wajib diisi',
            'laporan_visit.max' => 'Laporan visit maksimal 3000 karakter',
            'transaksi.*' => 'Status transaksi wajib dipilih',
        ];
    }
}
