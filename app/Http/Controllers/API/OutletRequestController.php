<?php

namespace App\Http\Controllers\API;

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Exceptions\Api\ResourceNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Requests\API\OutletRequests\DecideOutletRequestRequest;
use App\Http\Requests\API\OutletRequests\ResubmitOutletRequestRequest;
use App\Http\Requests\API\OutletRequests\StoreOutletRequestRequest;
use App\Http\Resources\OutletRequest\OutletRequestResource;
use App\Models\OutletRequest;
use App\Models\User;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\OutletRequests\OutletRequestMedia;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Outlet requests over the API: "mine" for requesters, "inbox" for whoever
 * may decide the active step. Every write goes through OutletRequestEngine.
 */
class OutletRequestController extends Controller
{
    private const RELATIONS = ['allSteps', 'requestedBy:id,nama_lengkap,deleted_at', 'outlet', 'outlet.details', 'detail', 'register', 'replacement'];

    public function __construct(
        private OutletRequestEngine $engine,
        private OutletRequestAuthority $authority,
        private OutletRequestMedia $media,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'scope' => ['sometimes', Rule::in(['mine', 'inbox'])],
            'status' => ['sometimes', 'nullable', Rule::enum(OutletRequestStatus::class)],
            'outlet_id' => ['sometimes', 'nullable', 'integer'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $perPage = min($request->integer('per_page', 20), 50);
        $query = OutletRequest::query()
            ->with(self::RELATIONS)
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->string('status')->toString()))
            ->when($request->filled('outlet_id'), fn ($query) => $query->where('outlet_id', $request->integer('outlet_id')))
            ->latest('id');

        $page = $request->input('scope', 'mine') === 'inbox'
            ? $this->inbox($query, $user, $perPage, $request->integer('page', 1))
            : $query->where('requested_by_id', $user->id)->paginate($perPage);

        return OutletRequestResource::collection($page)->additional([
            'meta' => $this->meta('berhasil', 200, [
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'last_page' => $page->lastPage(),
                ],
            ]),
            'errors' => null,
        ])->response();
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $outletRequest = $this->viewable($request->user(), $id);
        $outletRequest->load('events');

        return $this->respond($outletRequest, 'berhasil');
    }

    public function store(StoreOutletRequestRequest $request): JsonResponse
    {
        $staged = $this->media->stage($request);

        try {
            $outletRequest = $this->engine->submit($request->user(), [
                ...$request->safe()->only(['type', 'outlet_id', 'outlet_detail_id', 'reason', 'client_request_id', 'observation_id', 'source_request_id']),
                'payload' => $request->validated('payload') ?? [],
                'draft' => $request->boolean('draft'),
            ], $staged['media'], $staged['evidence']);
        } catch (Throwable $e) {
            $this->media->discard(OutletRequestMedia::paths($staged));

            throw $e;
        }

        if (! $outletRequest->wasRecentlyCreated) {
            $this->media->discard(OutletRequestMedia::paths($staged));
        }

        $outletRequest->load([...self::RELATIONS, 'events']);

        $created = $outletRequest->wasRecentlyCreated;

        return $this->respond($outletRequest, $this->outcome($outletRequest, 'Pengajuan tersimpan'), $created ? 201 : 200);
    }

    public function decide(DecideOutletRequestRequest $request, int $id): JsonResponse
    {
        $outletRequest = $this->engine->decide($this->viewable($request->user(), $id), $request->user(), $request->validated());

        return $this->respond($outletRequest->load([...self::RELATIONS, 'events']), 'Keputusan tersimpan');
    }

    public function resubmit(ResubmitOutletRequestRequest $request, int $id): JsonResponse
    {
        $outletRequest = $this->viewable($request->user(), $id);
        $clientRequestId = $request->validated('client_request_id');
        $staged = $this->media->stage($request);

        try {
            $outletRequest = $this->engine->resubmit($outletRequest, $request->user(), [
                'reason' => $request->validated('reason'),
                'payload' => $request->validated('payload') ?? [],
                'draft' => $request->boolean('draft'),
                'client_request_id' => $clientRequestId,
            ], $staged['media'], $staged['evidence']);
        } catch (Throwable $e) {
            $this->media->discard(OutletRequestMedia::paths($staged));

            // Refused because it was stored already: the same submission, sent again after its answer got lost.
            // A request that was returned since then still waits for this correction.
            $waits = in_array($outletRequest->refresh()->status, [OutletRequestStatus::Draft, OutletRequestStatus::Revision], true);

            if (! $clientRequestId || $waits || ! $outletRequest->events()->where('data->client_request_id', $clientRequestId)->exists()) {
                throw $e;
            }
        }

        return $this->respond($outletRequest->load([...self::RELATIONS, 'events']), $this->outcome($outletRequest, 'Pengajuan dikirim ulang'));
    }

    /** What the sender can do now, which differs from a plain wait for approval. */
    private function outcome(OutletRequest $outletRequest, string $otherwise): string
    {
        return match (true) {
            $outletRequest->status === OutletRequestStatus::Approved => $outletRequest->type === OutletRequestType::ManualVisit ? 'Visit tercatat.' : 'Data outlet tersimpan.',
            $outletRequest->status !== OutletRequestStatus::Pending => $otherwise,
            $outletRequest->type === OutletRequestType::AddDetail => 'Gerai baru sudah bisa dikunjungi. Persetujuan menyusul.',
            $outletRequest->type === OutletRequestType::ManualVisit => 'Laporan terkirim. Visit tercatat setelah disetujui.',
            $outletRequest->type === OutletRequestType::ResetDetail => 'Laporan terkirim. Outlet direset setelah disetujui.',
            $outletRequest->type === OutletRequestType::MoveDetail => 'Gerai sudah bisa dikunjungi di alamat baru. Persetujuan menyusul.',
            default => $otherwise,
        };
    }

    private function inbox($query, User $user, int $perPage, int $page): LengthAwarePaginator
    {
        $decidable = $query->awaitingDecisionBy($user)
            ->get()
            ->filter(fn (OutletRequest $outletRequest): bool => $this->authority->decidableStep($user, $outletRequest) !== null
                || $this->authority->decidableStep($user, $outletRequest, 'REJECT') !== null)
            ->values();

        return new LengthAwarePaginator(
            $decidable->forPage($page, $perPage)->values(),
            $decidable->count(),
            $perPage,
            $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath()],
        );
    }

    private function viewable(User $user, int $id): OutletRequest
    {
        $outletRequest = OutletRequest::query()->with(self::RELATIONS)->find($id);

        if (! $outletRequest || ! $this->authority->canView($user, $outletRequest)) {
            throw new ResourceNotFoundException('Pengajuan tidak ditemukan');
        }

        return $outletRequest;
    }

    private function respond(OutletRequest $outletRequest, string $message, int $status = 200): JsonResponse
    {
        return (new OutletRequestResource($outletRequest))
            ->additional(['meta' => $this->meta($message, $status), 'errors' => null])
            ->response()
            ->setStatusCode($status);
    }

    private function meta(string $message, int $code, array $extra = []): array
    {
        return ['code' => $code, 'status' => 'success', 'message' => $message, ...$extra];
    }
}
