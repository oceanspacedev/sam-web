<?php

namespace App\Http\Controllers\API;

use App\Enums\SupportCategory;
use App\Exceptions\Api\ResourceNotFoundException;
use App\Http\Controllers\Controller;
use App\Http\Resources\SupportTicketResource;
use App\Models\SupportTicket;
use App\Models\User;
use App\Rules\EvidenceFiles;
use App\Services\OutletRequests\OutletRequestMedia;
use App\Services\Support\HelpReports;
use App\Services\Support\SupportDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Throwable;

/** The help menu of the app: all reports of the user, and the conversations with the office. */
class SupportTicketController extends Controller
{
    public const DIRECTORY = 'support-tickets';

    public function __construct(private SupportDesk $desk, private OutletRequestMedia $media) {}

    public function reports(Request $request, HelpReports $reports): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1']]);
        $page = $reports->of($request->user(), $request->integer('page', 1), min($request->integer('per_page', 20), 50));

        return response()->json([
            'meta' => [
                'code' => 200,
                'status' => 'success',
                'message' => 'berhasil',
                'pagination' => [
                    'current_page' => $page->currentPage(),
                    'per_page' => $page->perPage(),
                    'total' => $page->total(),
                    'last_page' => $page->lastPage(),
                ],
            ],
            'data' => $page->getCollection()->map->forApp()->all(),
            'errors' => null,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'category' => ['required', Rule::enum(SupportCategory::class)],
            'client_request_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'max:5000'],
            'attachments' => ['nullable', new EvidenceFiles],
            'device' => ['sometimes', 'array:app,os,model'],
            'device.*' => ['nullable', 'string', 'max:100'],
        ], ['body.required' => 'Isi laporan wajib diisi.']);
        $user = $request->user();

        $ticket = $this->withFiles($request, fn (array $files): SupportTicket => $this->desk->open($user, [
            'category' => $input['category'],
            'client_request_id' => $input['client_request_id'],
            'body' => $input['body'],
            'source' => SupportTicket::FROM_APP,
            'reporter_name' => $user->nama_lengkap,
            'device' => $this->device($input['device'] ?? []),
        ], $files), kept: fn (SupportTicket $ticket): bool => $ticket->wasRecentlyCreated);

        return $this->respond($ticket, 'Laporan terkirim ke admin', $ticket->wasRecentlyCreated ? 201 : 200);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        return $this->respond($this->own($request->user(), $id), 'berhasil');
    }

    public function write(Request $request, int $id): JsonResponse
    {
        $input = $request->validate([
            'client_request_id' => ['required', 'uuid'],
            'body' => ['required_without:attachments', 'nullable', 'string', 'max:5000'],
            'attachments' => ['nullable', new EvidenceFiles],
        ], ['body.required_without' => 'Tulis pesan atau lampirkan foto.']);
        $ticket = $this->own($request->user(), $id);
        $isRetry = $ticket->messages()->where('client_request_id', $input['client_request_id'])->exists();

        return $this->respond($isRetry ? $ticket : $this->withFiles($request, fn (array $files): SupportTicket => $this->desk->write(
            $ticket, $request->user(), $input['body'] ?? '', $files, $input['client_request_id'],
        )), 'Pesan terkirim');
    }

    public function close(Request $request, int $id): JsonResponse
    {
        return $this->respond($this->desk->close($this->own($request->user(), $id)), 'Laporan selesai');
    }

    private function own(User $user, int $id): SupportTicket
    {
        return SupportTicket::query()->where('user_id', $user->id)->find($id) ?? throw new ResourceNotFoundException('Laporan tidak ditemukan');
    }

    /** @return array<string, string>|null labelled, as the office reads them */
    private function device(array $device): ?array
    {
        return array_filter([
            'Versi aplikasi' => $device['app'] ?? null,
            'Sistem HP' => $device['os'] ?? null,
            'Tipe HP' => $device['model'] ?? null,
        ]) ?: null;
    }

    /**
     * @param  callable(list<string>): SupportTicket  $use
     * @param  (callable(SupportTicket): bool)|null  $kept  whether the files were used after all
     */
    private function withFiles(Request $request, callable $use, ?callable $kept = null): SupportTicket
    {
        $stored = $this->media->stageFiles([], EvidenceFiles::from($request->file('attachments')), self::DIRECTORY)['evidence'];

        try {
            $ticket = $use($stored);
        } catch (Throwable $failure) {
            $this->media->discard($stored);

            throw $failure;
        }

        if ($kept && ! $kept($ticket)) {
            $this->media->discard($stored);
        }

        return $ticket;
    }

    private function respond(SupportTicket $ticket, string $message, int $code = 200): JsonResponse
    {
        return (new SupportTicketResource($ticket->load('messages')))
            ->additional(['meta' => ['code' => $code, 'status' => 'success', 'message' => $message], 'errors' => null])
            ->response()
            ->setStatusCode($code);
    }
}
