<?php

namespace App\Services\OutletRequests;

use App\Enums\LimitMode;
use App\Enums\OperationalStatus;
use App\Enums\OutletRequestType;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\Register;
use App\Models\User;
use App\Services\SystemSettingResolver;
use Illuminate\Support\Arr;

class OutletRequestApplier
{
    public function __construct(
        private OutletWriter $writer,
        private PlanFollowUp $plans,
        private SystemSettingResolver $settings,
    ) {}

    /**
     * Writes the approved request. For a change of an existing customer,
     * $request->outlet holds the master and every point as the engine read
     * them with FOR UPDATE at final approval; operations work on those rows.
     *
     * @param  array<string, mixed>|null  $payload  the part to write, when not the whole proposal
     * @return array<string, mixed> stored as the request's result
     */
    public function apply(OutletRequest $request, User $actor, ?array $payload = null): array
    {
        $payload ??= $request->payload ?? [];
        $outlet = $request->outlet;
        $detail = $request->detail;

        return match ($request->type) {
            OutletRequestType::Noo => $this->createCustomer($request, $actor),
            OutletRequestType::AddDetail => $this->confirmPoint($request, $outlet, $payload, $actor),
            OutletRequestType::MoveDetail, OutletRequestType::UpdateDetail => $this->maintained($request, $outlet, $actor, [
                'outlet_id' => $outlet->id,
                'outlet_detail_id' => $detail->id,
                'archive_id' => $this->writer->updateDetail($detail, $this->pointAttributes($payload), $actor, $request)?->id,
            ]),
            OutletRequestType::CloseDetail => $this->closeDetail($request, $outlet, $detail, $payload, $actor),
            OutletRequestType::CloseOutlet => $this->closeOutlet($request, $outlet, $payload, $actor),
            OutletRequestType::ReopenDetail => $this->reopen($request, $outlet, [$detail->id], $actor, reopenMaster: false),
            OutletRequestType::ReopenOutlet => $this->reopen($request, $outlet, $payload['detail_ids'] ?? [], $actor, reopenMaster: true),
            OutletRequestType::UpdateProfile => $this->maintained($request, $outlet, $actor, [
                'outlet_id' => $outlet->id,
                'archive_id' => $this->writer->updateMaster($outlet, Arr::only($payload, [...OutletRequestType::PROFILE_FIELDS, ...OutletRequestType::PROFILE_MEDIA_FIELDS]), $actor, $request)?->id,
            ]),
            OutletRequestType::UpdateLimit => $this->updateLimit($request, $outlet, $payload, $actor),
        };
    }

    private function createCustomer(OutletRequest $request, User $actor): array
    {
        /** @var Register $register */
        $register = Register::query()->whereKey($request->register_id)->lockForUpdate()->firstOrFail();
        $payload = $request->payload ?? [];
        $register->forceFill(['kode_outlet' => $payload['kode_outlet'], 'limit' => $payload['limit'] ?? $register->limit]);

        $master = [
            'register_id' => $register->id,
            'kode_outlet' => $register->kode_outlet,
            'nama_outlet' => $register->nama_outlet,
            'nama_pemilik_outlet' => $register->nama_pemilik_outlet,
            'nomer_tlp_outlet' => $register->nomer_tlp_outlet,
            'badanusaha_id' => $register->badanusaha_id,
            'divisi_id' => $register->divisi_id,
            'region_id' => $register->region_id,
            'cluster_id' => $register->cluster_id,
            'distric' => $register->distric,
            'alamat_outlet' => $register->alamat_outlet,
            'latlong' => $register->latlong,
            'radius' => $this->defaultRadius($register->badanusaha_id, $register->divisi_id, $register->region_id, $register->cluster_id),
            'poto_shop_sign' => $register->poto_shop_sign,
            'poto_depan' => $register->poto_depan,
            'poto_kiri' => $register->poto_kiri,
            'poto_kanan' => $register->poto_kanan,
            'poto_ktp' => $register->poto_ktp,
            'video' => $register->video,
            'status_outlet' => 'MAINTAIN',
            'operational_status' => OperationalStatus::Active,
            'limit_mode' => LimitMode::Shared,
            'limit' => $register->limit,
            'custom_attributes' => $register->custom_attributes,
        ];

        $outlet = Outlet::withTrashed()->where('register_id', $register->id)->lockForUpdate()->first();

        if ($outlet) {
            $this->writer->updateMaster($outlet, Arr::except($master, ['register_id']), $actor, $request);
        } else {
            $outlet = $this->writer->createMaster($master, [
                'name' => $register->nama_outlet,
                'source_register_id' => $register->id,
                'source_request_id' => $request->id,
            ]);
        }

        Register::withoutEvents(fn () => $register->forceFill([
            'status' => 'APPROVED',
            'approved_by_id' => $actor->id,
            'approved_at' => now(),
            'keterangan' => null,
        ])->save());

        $this->plans->convertRegisterPlans($register, $outlet);

        return [
            'outlet_id' => $outlet->id,
            'outlet_detail_id' => (int) OutletDetail::query()->where('outlet_id', $outlet->id)->min('id'),
            'kode_outlet' => $outlet->kode_outlet,
            'new_customer' => true,
        ];
    }

    /**
     * Opens the point of an ADD_DETAIL request for visits while the request
     * waits. A resubmitted request rewrites its point, a reapplied one takes
     * over the point and the visits of the refused request. Radius and limit
     * wait for the approval.
     */
    public function openPoint(OutletRequest $request, Outlet $outlet, User $actor): void
    {
        $payload = $request->payload ?? [];
        $attributes = [
            ...Arr::except($this->pointAttributes($payload), 'radius'),
            'radius' => $this->defaultRadius($outlet->badanusaha_id, $outlet->divisi_id, $payload['region_id'] ?? null, $payload['cluster_id'] ?? null),
            'source_register_id' => $request->register_id,
            'source_request_id' => $request->id,
        ];
        $own = $this->pointOf($request->id, $outlet);
        $source = $this->refusedSource($request, $outlet);

        if ($own) {
            $this->writer->updateDetail($own, $attributes, $actor, $request);
        } elseif ($source) {
            $this->writer->updateDetail($this->pointOf($source->id, $outlet), [...$attributes, ...$this->opening()], $actor, $request);
            $source->visits()->update(['outlet_request_id' => $request->id]);
        } else {
            $this->writer->addDetail($outlet, [...$attributes, 'operational_status' => OperationalStatus::Active], $actor, $request);
        }

        $this->plans->syncOutlet($outlet);
    }

    /** Takes the point of a rejected or cancelled ADD_DETAIL out of use. Its visits stay. */
    public function withdrawPoint(OutletRequest $request, Outlet $outlet, User $actor, string $reason): void
    {
        $point = $this->pointOf($request->id, $outlet);

        if ($point === null) {
            return;
        }

        $this->writer->updateDetail($point, [
            'operational_status' => OperationalStatus::Closed,
            'status_reason' => $reason,
            'reopen_on' => null,
            'status_changed_at' => now(),
        ], $actor, $request);
        $this->plans->syncOutlet($outlet);
    }

    private function confirmPoint(OutletRequest $request, Outlet $outlet, array $payload, User $actor): array
    {
        $point = $this->pointOf($request->id, $outlet);
        $this->writer->updateDetail($point, [
            'radius' => $payload['radius'] ?? $point->radius,
            'limit' => $outlet->limit_mode === LimitMode::PerDetail ? ($payload['limit'] ?? $point->limit) : null,
        ], $actor, $request);

        return ['outlet_id' => $outlet->id, 'outlet_detail_id' => $point->id, 'new_customer' => false];
    }

    /** The refused request that opened the point $request asks for again. A draft cancelled in between opened none. */
    private function refusedSource(OutletRequest $request, Outlet $outlet): ?OutletRequest
    {
        $source = $request->parent;

        return $source === null || $this->pointOf($source->id, $outlet) ? $source : $this->refusedSource($source, $outlet);
    }

    /** The point a request opened. */
    private function pointOf(int $requestId, Outlet $outlet): ?OutletDetail
    {
        return $outlet->details->firstWhere('source_request_id', $requestId);
    }

    /** Fresh data puts an UNMAINTAIN or UNPRODUCTIVE outlet back in service. */
    private function maintained(OutletRequest $request, Outlet $outlet, User $actor, array $result): array
    {
        if ($outlet->status_outlet !== 'MAINTAIN') {
            $this->writer->updateMaster($outlet, ['status_outlet' => 'MAINTAIN'], $actor, $request);
        }

        return $result;
    }

    private function closeDetail(OutletRequest $request, Outlet $outlet, OutletDetail $detail, array $payload, User $actor): array
    {
        $archive = $this->writer->updateDetail($detail, $this->closure($request, $payload), $actor, $request);
        $this->plans->syncOutlet($outlet);

        return ['outlet_id' => $outlet->id, 'outlet_detail_id' => $detail->id, 'archive_id' => $archive?->id];
    }

    private function closeOutlet(OutletRequest $request, Outlet $outlet, array $payload, User $actor): array
    {
        $closure = $this->closure($request, $payload);
        $this->writer->updateMaster($outlet, $closure, $actor, $request);

        $closed = [];
        foreach ($outlet->details as $detail) {
            if ($detail->operational_status === OperationalStatus::Closed || $detail->operational_status === $closure['operational_status']) {
                continue;
            }

            $this->writer->updateDetail($detail, $closure, $actor, $request);
            $closed[] = $detail->id;
        }

        $this->plans->syncOutlet($outlet);

        return ['outlet_id' => $outlet->id, 'closed_detail_ids' => $closed];
    }

    private function reopen(OutletRequest $request, Outlet $outlet, array $detailIds, User $actor, bool $reopenMaster): array
    {
        $active = $this->opening();

        if ($reopenMaster) {
            $this->writer->updateMaster($outlet, $active, $actor, $request);
        }

        foreach ($outlet->details->whereIn('id', array_map('intval', $detailIds)) as $detail) {
            $this->writer->updateDetail($detail, $active, $actor, $request);
        }

        $this->plans->syncOutlet($outlet);

        return ['outlet_id' => $outlet->id, 'reopened_detail_ids' => array_values(array_map('intval', $detailIds))];
    }

    private function updateLimit(OutletRequest $request, Outlet $outlet, array $payload, User $actor): array
    {
        $mode = LimitMode::from($payload['limit_mode']);
        $this->writer->updateMaster($outlet, [
            'limit_mode' => $mode,
            'limit' => $mode === LimitMode::Shared ? (int) $payload['limit'] : null,
        ], $actor, $request);

        if ($mode === LimitMode::PerDetail) {
            foreach ($payload['detail_limits'] ?? [] as $detailId => $limit) {
                $detail = $outlet->details->firstWhere('id', (int) $detailId);
                $detail && $this->writer->updateDetail($detail, ['limit' => (int) $limit], $actor, $request);
            }
        }

        return ['outlet_id' => $outlet->id, 'limit_mode' => $mode->value];
    }

    private function closure(OutletRequest $request, array $payload): array
    {
        return [
            'operational_status' => OperationalStatus::fromClosure($payload['closure_type']),
            'status_reason' => $request->reason,
            'reopen_on' => $payload['reopen_on'] ?? null,
            'status_changed_at' => now(),
        ];
    }

    /** @return array<string, mixed> */
    private function opening(): array
    {
        return ['operational_status' => OperationalStatus::Active, 'status_reason' => null, 'reopen_on' => null, 'status_changed_at' => now()];
    }

    /** @return array<string, mixed> */
    private function pointAttributes(array $payload): array
    {
        return Arr::only($payload, [...OutletRequestType::DETAIL_FIELDS, ...OutletRequestType::MEDIA_FIELDS]);
    }

    private function defaultRadius(?int $badanUsahaId, ?int $divisiId, ?int $regionId, ?int $clusterId): int
    {
        return $this->settings->defaultRegisterRadiusForIds($badanUsahaId, $divisiId, $regionId, $clusterId, 100);
    }
}
