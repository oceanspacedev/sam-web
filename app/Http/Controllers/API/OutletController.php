<?php

namespace App\Http\Controllers\API;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Exceptions\Api\ResourceNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\UpdateOutletRequest;
use App\Http\Resources\Outlet\OutletChangeArchiveResource;
use App\Http\Resources\Outlet\OutletCompactResource;
use App\Http\Resources\Outlet\OutletResource;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Models\User;
use App\Services\OutletRequests\OutletMaintenance;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\OutletRequests\OutletRequestMedia;
use App\Services\RegisterAttributeService;
use App\Services\VisitPoints;
use App\Support\VisitPlace;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Ramsey\Uuid\Uuid;
use Throwable;

class OutletController extends Controller
{
    private const OUTLET_STATUS_FILTERS = [
        'MAINTAIN' => 'MAINTAIN',
        'MAINTANCE' => 'MAINTAIN',
        'UNMAINTAIN' => 'UNMAINTAIN',
        'UNMAINTANCE' => 'UNMAINTAIN',
        'UNPRODUCTIVE' => 'UNPRODUCTIVE',
    ];

    private const LAST_APP_VERSION_WITH_ONE_LOCATION = '2.8.2';

    public function __construct(
        private OutletRequestAuthority $authority,
        private OutletRequestEngine $requests,
        private OutletRequestMedia $media,
        private OutletMaintenance $maintenance,
        private VisitPoints $visitPoints,
    ) {}

    public function fetch(Request $request)
    {
        // Basic input validation for filters
        $request->validate([
            'compact' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1',
            'search' => 'sometimes|string',
            'per_page' => 'sometimes|integer|min:1',
            'status_outlet' => ['nullable', 'string', Rule::in(array_keys(self::OUTLET_STATUS_FILTERS))],
            'badanusaha_id' => 'nullable|integer|min:1',
            'divisi_id' => 'nullable|integer|min:1',
            'region_id' => 'nullable|integer|min:1',
            'cluster_id' => 'nullable|integer|min:1',
            'lat' => 'nullable|numeric',
            'lng' => 'nullable|numeric',
        ]);

        $user = Auth::user();
        // Default compact=true for lighter list payloads
        $compact = $request->boolean('compact', true);
        $hasLocationParams = $request->filled(['lat', 'lng']);

        // Base query with conditional eager loading
        $relations = $compact
            ? ['badanusaha:id,name', 'cluster:id,name', 'region:id,name', 'divisi:id,name']
            : ['badanusaha', 'cluster', 'region', 'divisi'];

        $query = Outlet::with($relations);

        if ($compact) {
            $query->select([
                'id',
                'kode_outlet',
                'nama_outlet',
                'status_outlet',
                'operational_status',
                'latlong',
                'radius',
                'badanusaha_id',
                'divisi_id',
                'region_id',
                'cluster_id',
            ]);
        }

        $query->visibleTo($user)->withAccessibleDetails($user);

        // Apply search filter
        if ($request->filled('search')) {
            $query->filter($request->search);
        }

        if ($status = $this->normalizeOutletStatusFilter($request->query('status_outlet'))) {
            $query->where('status_outlet', $status);
        }

        foreach (['badanusaha_id', 'divisi_id'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, $request->integer($field));
            }
        }

        foreach (['region_id', 'cluster_id'] as $field) {
            if ($request->filled($field)) {
                $query->whereHas('details', fn (Builder $details) => $details->visibleTo($user)->where($field, $request->integer($field)));
            }
        }

        // Determine resource class based on compact mode
        $resourceClass = $compact ? OutletCompactResource::class : OutletResource::class;

        // Apply nearby location filter if lat/lng provided
        if ($hasLocationParams) {
            $lat = (float) $request->lat;
            $lng = (float) $request->lng;
            $query->nearbyLocation($lat, $lng, 10);

            // Get results without pagination for nearby search
            $outlets = $query->get();

            return $resourceClass::collection($outlets)->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'berhasil',
                ],
                'errors' => null,
            ]);
        }

        // Normal pagination for non-nearby search
        $perPage = min($request->integer('per_page', 10), 50);
        $outlets = $query->orderBy('nama_outlet')->paginate($perPage);

        return $resourceClass::collection($outlets)->additional([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
                'pagination' => [
                    'current_page' => $outlets->currentPage(),
                    'per_page' => $outlets->perPage(),
                    'total' => $outlets->total(),
                    'last_page' => $outlets->lastPage(),
                ],
            ],
            'errors' => null,
        ]);
    }

    private function normalizeOutletStatusFilter(?string $status): ?string
    {
        if ($status === null) {
            return null;
        }

        $status = strtoupper(trim($status));

        return self::OUTLET_STATUS_FILTERS[$status] ?? null;
    }

    public function show(Request $request, int $id)
    {
        $user = Auth::user();
        $outlet = $this->visibleOutlet($user, $id);

        return (new OutletResource($outlet))
            ->withAllowedRequestTypes($this->authority->allowedTypes($user, $outlet))
            ->measuredByServerOnly($this->appMissesLocations($request, $user, $outlet))
            ->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'berhasil',
                ],
                'errors' => null,
            ]);
    }

    /**
     * SAM App up to 2.8.2 measures only to the location shown here. It would stop a check-in the
     * server accepts at a branch, or at the new address of a move under review.
     */
    private function appMissesLocations(Request $request, User $user, Outlet $outlet): bool
    {
        $version = trim((string) $request->header(RegisterAttributeService::APP_VERSION_HEADER));

        if (version_compare($version, self::LAST_APP_VERSION_WITH_ONE_LOCATION, '>')) {
            return false;
        }

        $known = $outlet->pointFor($user)?->latlong;

        return $this->visitPoints->visitable($user, $outlet)
            ->flatMap(fn (OutletDetail $point) => VisitPlace::of($point, $user))
            ->contains(fn (VisitPlace $place): bool => $place->point->latlong !== $known);
    }

    /**
     * Older app versions update an outlet directly. That write now becomes
     * requests: address, GPS and photos as Koreksi Data Titik on the chosen
     * point (`outlet_detail_id`, or the only point the user can access), owner
     * and KTP as Ubah Profil. Missing data is saved at once (200); changing a
     * set value waits for approval (202). A closed outlet never reopens here.
     */
    public function update(UpdateOutletRequest $request, int $id): JsonResponse
    {
        $user = $request->user();
        $outlet = $this->visibleOutlet($user, $id);
        $files = $this->legacyFiles($request);
        $point = array_filter($request->only(['alamat_outlet', 'latlong']), 'filled');
        $profile = array_filter([
            'nama_pemilik_outlet' => $request->filled('nama_pemilik_outlet') ? Str::upper($request->input('nama_pemilik_outlet')) : null,
            'nomer_tlp_outlet' => $request->input('nomer_tlp_outlet'),
        ], 'filled');

        $submissions = [];

        if ($point !== [] || Arr::only($files, OutletRequestType::MEDIA_FIELDS) !== []) {
            $detail = OutletMaintenance::pointFor($outlet->details, $request->input('outlet_detail_id'));
            $submissions[] = [OutletRequestType::UpdateDetail, $detail->id, $point];
        }

        if ($profile !== [] || Arr::only($files, OutletRequestType::PROFILE_MEDIA_FIELDS) !== []) {
            $submissions[] = [OutletRequestType::UpdateProfile, null, $profile];
        }

        if ($submissions === []) {
            throw OutletRequestRuleException::because('no_change', 'Tidak ada data yang berubah dari data saat ini.');
        }

        $staged = $this->media->stageFiles($files);

        try {
            $outcomes = DB::transaction(function () use ($user, $outlet, $submissions, $staged, $request): array {
                // Before any plain read, which would hide what another transaction commits while this one waits.
                Outlet::query()->whereKey($outlet->id)->lockForUpdate()->value('id');

                return array_map(
                    fn (array $submission) => $this->submitLegacy($user, $outlet, $submission, $staged['media'], $request->input('client_request_id')),
                    $submissions,
                );
            });
        } catch (Throwable $e) {
            $this->media->discard(OutletRequestMedia::paths($staged));

            throw $e;
        }

        [$created, $refusals] = collect($outcomes)->partition(fn ($outcome): bool => $outcome instanceof OutletRequest);
        $used = $created
            ->filter(fn (OutletRequest $outletRequest): bool => $outletRequest->wasRecentlyCreated)
            ->flatMap(fn (OutletRequest $outletRequest): array => Arr::only($staged['media'], $outletRequest->type->mediaFields()));
        $this->media->discard(array_values(array_diff($staged['media'], $used->all())));

        if ($created->isEmpty()) {
            throw $refusals->sortByDesc(fn (OutletRequestRuleException $refusal): bool => $refusal->reason() === 'already_requested')->first();
        }

        $ids = $created->pluck('id')->values()->all();
        $saved = $refusals->every(fn (OutletRequestRuleException $refusal): bool => $refusal->reason() === 'no_change')
            && $created->every(fn (OutletRequest $outletRequest): bool => $outletRequest->status === OutletRequestStatus::Approved);

        Log::channel('outlet')->info('Pembaruan outlet versi lama diteruskan sebagai pengajuan', [
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
            'outlet_request_ids' => $ids,
        ]);

        return (new OutletResource($this->visibleOutlet($user, $id)))->additional([
            'meta' => [
                'code' => $saved ? 200 : 202,
                'status' => 'success',
                'message' => $saved
                    ? 'Data outlet tersimpan.'
                    : 'Data yang masih kosong langsung tersimpan. Perubahan data yang sudah terisi berlaku setelah disetujui.',
                'archive_id' => $created->pluck('result.archive_id')->filter()->first(),
                'outlet_request_ids' => $ids,
            ],
            'errors' => null,
        ])->response()->setStatusCode($saved ? 200 : 202);
    }

    /** The request, or the refusal when there is nothing new to send for this part. */
    private function submitLegacy(User $user, Outlet $outlet, array $submission, array $media, ?string $clientRequestId): OutletRequest|OutletRequestRuleException
    {
        [$type, $detailId, $payload] = $submission;

        try {
            return $this->requests->submit($user, [
                'type' => $type->value,
                'outlet_id' => $outlet->id,
                'outlet_detail_id' => $detailId,
                'client_request_id' => $clientRequestId
                    ? Uuid::uuid5(Uuid::NAMESPACE_URL, 'legacy-outlet-update:'.$clientRequestId.':'.$type->value)->toString()
                    : (string) Str::uuid(),
                'reason' => 'Diajukan dari pembaruan outlet aplikasi versi lama.',
                'payload' => $payload,
            ], Arr::only($media, $type->mediaFields()));
        } catch (OutletRequestRuleException $refusal) {
            if (in_array($refusal->reason(), ['no_change', 'already_requested'], true)) {
                return $refusal;
            }

            throw $refusal;
        }
    }

    /**
     * Files by outlet column. Unnamed photo0..4 and photos[] map by their file
     * name, the later one winning, as the old endpoint did.
     *
     * @return array<string, UploadedFile>
     */
    private function legacyFiles(Request $request): array
    {
        $files = [];

        foreach ([...OutletRequestMedia::PHOTO_FIELDS, 'video'] as $field) {
            if (($file = $request->file($field)) instanceof UploadedFile) {
                $files[$field] = $file;
            }
        }

        $unnamed = [
            ...array_map(fn (int $i) => $request->file('photo'.$i), range(0, 4)),
            ...(array) $request->file('photos', []),
        ];

        foreach (array_filter($unnamed, fn ($file) => $file instanceof UploadedFile) as $file) {
            $name = $file->getClientOriginalName();
            $field = match (true) {
                Str::contains($name, 'fotodepan') => 'poto_depan',
                Str::contains($name, 'fotokanan') => 'poto_kanan',
                Str::contains($name, 'fotokiri') => 'poto_kiri',
                Str::contains($name, 'fotoktp') => 'poto_ktp',
                default => 'poto_shop_sign',
            };
            $files[$field] = $file;
        }

        return $files;
    }

    /**
     * Clears a point's address, GPS and photos (KTP kept), and the owner of a
     * single-point outlet. A multi-point outlet needs `outlet_detail_id`.
     * PATCH /outlet/{id}/reset
     */
    public function reset(Request $request, int $id): JsonResponse
    {
        return $this->resetPoint($request, $id, locationOnly: false);
    }

    /**
     * Clears a point's GPS with its address and photos, so it is captured again.
     * PATCH /outlet/{id}/reset-location
     */
    public function resetLocation(Request $request, int $id): JsonResponse
    {
        return $this->resetPoint($request, $id, locationOnly: true);
    }

    private function resetPoint(Request $request, int $id, bool $locationOnly): JsonResponse
    {
        $request->validate(['outlet_detail_id' => ['sometimes', 'nullable', 'integer']]);
        $user = $request->user();

        return DB::transaction(function () use ($request, $id, $user, $locationOnly): JsonResponse {
            $outlet = $this->visibleOutlet($user, $id, lock: true);

            if (Gate::forUser($user)->denies($locationOnly ? 'resetLocation' : 'reset', $outlet)) {
                abort(403, $locationOnly
                    ? 'Anda tidak memiliki akses untuk reset lokasi outlet ini.'
                    : 'Anda tidak memiliki akses untuk reset data outlet ini.');
            }

            $point = OutletMaintenance::pointFor($outlet->details, $request->input('outlet_detail_id'));
            $archive = $this->maintenance->reset($outlet, $point, $user, $locationOnly, $this->archiveRequestMeta($request));
            $outlet->refresh();

            Log::channel('outlet')->info($locationOnly ? 'Reset lokasi outlet' : 'Reset outlet berhasil', [
                'user_id' => $user->id,
                'outlet_id' => $outlet->id,
                'outlet_detail_id' => $point->id,
                'reset_count_yearly' => $outlet->reset_count_yearly,
            ]);

            if (! $locationOnly) {
                return response()->json([
                    'meta' => [
                        'code' => 200,
                        'status' => 'success',
                        'message' => 'Media outlet berhasil direset',
                        'archive_id' => $archive?->id,
                    ],
                    'data' => null,
                    'errors' => null,
                ]);
            }

            return response()->json([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'Lokasi outlet dan data pendukung berhasil direset',
                ],
                'data' => [
                    'last_reset_at' => $outlet->last_reset_at,
                    'reset_count_yearly' => $outlet->reset_count_yearly,
                    'archive_id' => $archive?->id,
                    'outlet_detail_id' => $point->id,
                ],
                'errors' => null,
            ]);
        });
    }

    public function archives(Request $request, int $id)
    {
        $request->validate([
            'page' => 'sometimes|integer|min:1',
            'per_page' => 'sometimes|integer|min:1|max:50',
        ]);

        $user = Auth::user();
        $outlet = $this->visibleOutlet($user, $id);

        $perPage = min($request->integer('per_page', 10), 50);
        $archives = $outlet->changeArchives()
            ->where($this->visibleArchives($outlet))
            ->with(['actor:id,nama_lengkap', 'restoredBy:id,nama_lengkap'])
            ->latest()
            ->paginate($perPage);

        return OutletChangeArchiveResource::collection($archives)->additional([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'Riwayat perubahan outlet berhasil diambil',
                'pagination' => [
                    'current_page' => $archives->currentPage(),
                    'per_page' => $archives->perPage(),
                    'total' => $archives->total(),
                    'last_page' => $archives->lastPage(),
                ],
            ],
            'errors' => null,
        ])->response();
    }

    /** Writes back what a reset or legacy update archived; never code, organisation, limit or status. */
    public function restoreArchive(Request $request, int $id, int $archiveId)
    {
        $user = Auth::user();

        return DB::transaction(function () use ($request, $id, $archiveId, $user) {
            $outlet = $this->visibleOutlet($user, $id, lock: true);

            if (! $user->can('Reset:Outlet') && ! $user->can('Update:Outlet')) {
                abort(403, 'Anda tidak memiliki akses untuk restore data outlet ini.');
            }

            $sourceArchive = $outlet->changeArchives()
                ->whereKey($archiveId)
                ->where($this->visibleArchives($outlet))
                ->lockForUpdate()
                ->first()
                ?? throw new ResourceNotFoundException('Arsip perubahan outlet tidak ditemukan');

            if ($sourceArchive->outlet_detail_id === null && ! $outlet->isWhollyCoveredBy($user)) {
                abort(403, 'Memulihkan arsip master memerlukan akses ke semua titik outlet ini.');
            }

            $restoreArchive = $this->maintenance->restore($outlet, $sourceArchive, $user, $this->archiveRequestMeta($request));

            return (new OutletResource($this->visibleOutlet($user, $id)))->additional([
                'meta' => [
                    'code' => 200,
                    'status' => 'success',
                    'message' => 'Data outlet berhasil direstore dari arsip',
                    'archive_id' => $restoreArchive?->id,
                    'restored_from_id' => $sourceArchive->id,
                ],
                'errors' => null,
            ])->response();
        });
    }

    /**
     * Soft delete outlet. The code stays reserved (soft-deleted masters keep it).
     * DELETE /outlet/{id}
     */
    public function destroy(int $id)
    {
        $user = Auth::user();
        $outlet = $this->visibleOutlet($user, $id);

        if (Gate::forUser($user)->denies('delete', $outlet)) {
            abort(403, 'Menghapus outlet memerlukan izin hapus dan akses ke semua titik outlet ini.');
        }

        $outlet->delete();

        Log::channel('outlet')->info('Outlet dihapus', [
            'user_id' => $user->id,
            'outlet_id' => $outlet->id,
            'kode_outlet' => $outlet->kode_outlet,
        ]);

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'Outlet berhasil dihapus',
            ],
            'data' => null,
            'errors' => null,
        ]);
    }

    /**
     * Archives of the points the user can access. Master archives describe the
     * primary point, so they need access to that point.
     */
    private function visibleArchives(Outlet $outlet): Closure
    {
        $points = $outlet->details->modelKeys();
        $seesPrimary = in_array((int) OutletDetail::query()->where('outlet_id', $outlet->id)->min('id'), $points, true);

        return fn (Builder $query) => $query
            ->whereIn('outlet_detail_id', $points)
            ->when($seesPrimary, fn (Builder $query) => $query->orWhereNull('outlet_detail_id'));
    }

    private function visibleOutlet(User $user, int $id, bool $lock = false): Outlet
    {
        return Outlet::query()
            ->with(['badanusaha', 'cluster', 'region', 'divisi'])
            ->withAccessibleDetails($user)
            ->visibleTo($user)
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->find($id)
            ?? throw new ResourceNotFoundException('Outlet tidak ditemukan');
    }

    /**
     * @return array<string, string|null>
     */
    protected function archiveRequestMeta(Request $request): array
    {
        return [
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'path' => $request->path(),
            'method' => $request->method(),
        ];
    }
}
