<?php

namespace App\Http\Controllers\API;

use App\Exceptions\Api\ResourceNotFoundException;
use App\Http\Controllers\Controller;
use App\Models\Outlet;
use App\Models\OutletDetail;
use App\Models\OutletObservation;
use App\Models\User;
use App\Rules\EvidenceFiles;
use App\Services\FileUploadService;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestMedia;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * "Toko tutup saat dikunjungi". A note with evidence on a point the user can
 * reach. It changes no status and fulfils no plan; a closure request may
 * follow it (observation_id on POST /outlet-requests).
 */
class OutletObservationController extends Controller
{
    public function __construct(
        private OutletRequestAuthority $authority,
        private FileUploadService $files,
    ) {}

    public function index(Request $request, int $id): JsonResponse
    {
        $user = $request->user();
        $outlet = $this->outletFor($user, $id);
        $reachable = $outlet->details->filter(fn (OutletDetail $detail): bool => $this->covers($user, $detail))->pluck('id');

        $observations = OutletObservation::query()
            ->with(['user:id,nama_lengkap', 'detail:id,name', 'followUpRequest:id,type,status'])
            ->where('outlet_id', $outlet->id)
            ->whereIn('outlet_detail_id', $reachable)
            ->latest('id')
            ->paginate(min($request->integer('per_page', 20), 50));

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
                'pagination' => [
                    'current_page' => $observations->currentPage(),
                    'per_page' => $observations->perPage(),
                    'total' => $observations->total(),
                    'last_page' => $observations->lastPage(),
                ],
            ],
            'data' => $observations->getCollection()->map(fn (OutletObservation $observation) => $this->present($observation))->all(),
            'errors' => null,
        ]);
    }

    public function store(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'outlet_detail_id' => ['required', 'integer'],
            'reason' => ['required', 'string', 'max:2000'],
            'latlong' => ['nullable', 'string', 'regex:/^-?\d+(\.\d+)?,\s*-?\d+(\.\d+)?$/'],
            'client_request_id' => ['required', 'uuid'],
            'evidence' => ['nullable', new EvidenceFiles],
        ], [
            'reason.required' => 'Alasan wajib diisi.',
        ]);

        $user = $request->user();
        $outlet = $this->outletFor($user, $id);
        $detail = $outlet->details->firstWhere('id', (int) $validated['outlet_detail_id']);

        if (! $detail || ! $this->covers($user, $detail)) {
            throw new ResourceNotFoundException('Titik tidak ditemukan pada outlet ini');
        }

        if ($existing = $this->retried($user, $validated['client_request_id'])) {
            return $this->respond($existing, 200);
        }

        $evidence = array_map(fn (UploadedFile $file) => $this->files->uploadImageOptimized($file, 'document', [
            'directory' => OutletRequestMedia::DIRECTORY,
            'allowed_mimes' => ['jpg', 'jpeg', 'png', 'pdf'],
        ]), EvidenceFiles::from($request->file('evidence')));

        try {
            $observation = OutletObservation::query()->create([
                'outlet_id' => $outlet->id,
                'outlet_detail_id' => $detail->id,
                'user_id' => $user->id,
                'client_request_id' => $validated['client_request_id'],
                'reason' => $validated['reason'],
                'latlong' => $validated['latlong'] ?? null,
                'evidence' => $evidence,
            ]);
        } catch (UniqueConstraintViolationException) {
            return $this->respond($this->retried($user, $validated['client_request_id']), 200);
        }

        return $this->respond($observation, 201);
    }

    private function outletFor(User $user, int $id): Outlet
    {
        return Outlet::query()->with('details')->visibleTo($user)->find($id)
            ?? throw new ResourceNotFoundException('Outlet tidak ditemukan');
    }

    private function covers(User $user, OutletDetail $detail): bool
    {
        return $this->authority->covers($user, [OutletRequestAuthority::scopeOf($detail)]);
    }

    private function retried(User $user, string $clientRequestId): ?OutletObservation
    {
        return OutletObservation::query()->where('user_id', $user->id)->where('client_request_id', $clientRequestId)->first();
    }

    private function respond(OutletObservation $observation, int $status): JsonResponse
    {
        return response()->json([
            'meta' => ['code' => $status, 'status' => 'success', 'message' => 'Catatan kunjungan tersimpan'],
            'data' => $this->present($observation->loadMissing(['user:id,nama_lengkap', 'detail:id,name', 'followUpRequest:id,type,status'])),
            'errors' => null,
        ], $status);
    }

    private function present(OutletObservation $observation): array
    {
        return [
            'id' => $observation->id,
            'outlet_id' => $observation->outlet_id,
            'outlet_detail_id' => $observation->outlet_detail_id,
            'outlet_detail_name' => $observation->detail?->name,
            'reason' => $observation->reason,
            'latlong' => $observation->latlong,
            'evidence' => $observation->evidence ?? [],
            'user' => ['id' => $observation->user_id, 'name' => $observation->user?->nama_lengkap],
            'follow_up_request' => $observation->followUpRequest ? [
                'id' => $observation->followUpRequest->id,
                'type' => $observation->followUpRequest->type->value,
                'status' => $observation->followUpRequest->status->value,
            ] : null,
            'created_at' => $observation->created_at,
        ];
    }
}
