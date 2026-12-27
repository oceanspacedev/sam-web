<?php

namespace App\Http\Controllers\API;

use App\Enums\SupportCategory;
use App\Http\Controllers\Controller;
use App\Models\SupportTicket;
use App\Rules\EvidenceFiles;
use App\Services\OutletRequests\OutletRequestMedia;
use App\Services\Support\HelpReport;
use App\Services\Support\HelpReports;
use App\Services\Support\SupportDesk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * What helpdesk reads and sends, by its integration contract v1.3
 * (docs/helpdesk-integration.md). Its form offers only what needs no SAM
 * account: a manual visit or a reset is reported in the app, by the sales.
 */
class HelpdeskController extends Controller
{
    public function __construct(
        private HelpReports $reports,
        private SupportDesk $desk,
        private OutletRequestMedia $media,
    ) {}

    public function categories(): JsonResponse
    {
        return response()->json(['data' => array_map(fn (SupportCategory $category): array => [
            'key' => HelpReport::CATEGORY_KEYS[$category->value],
            'name' => $category->label().' SAM',
            'description' => $category->description(),
            'active' => true,
        ], SupportCategory::cases())]);
    }

    public function form(string $key): JsonResponse
    {
        $category = $this->category($key) ?? abort(Response::HTTP_NOT_FOUND, 'Kategori tidak ditemukan');

        return response()->json(['data' => [
            'key' => HelpReport::CATEGORY_KEYS[$category->value],
            'title' => $category->label().' SAM',
            'description' => $category->description().' Untuk Visit Manual dan Reset Outlet, buka menu Bantuan di aplikasi SAM.',
            'fields' => [
                ['key' => 'name', 'type' => 'text', 'label' => 'Nama', 'required' => true, 'prefill' => 'reporter.name', 'rules' => ['max' => 255]],
                ['key' => 'phone', 'type' => 'phone', 'label' => 'Nomor WhatsApp', 'required' => true, 'prefill' => 'reporter.phone', 'rules' => ['max' => 30]],
                ['key' => 'username', 'type' => 'text', 'label' => 'Username SAM', 'required' => false, 'help' => 'Kalau punya, supaya admin langsung menemukan akunnya.', 'rules' => ['max' => 100]],
                ['key' => 'body', 'type' => 'textarea', 'label' => $category === SupportCategory::AppProblem ? 'Apa yang terjadi?' : 'Tulis saran atau pertanyaan', 'required' => true, 'rules' => ['max' => 5000]],
                ['key' => 'attachments', 'type' => 'files', 'label' => 'Foto atau tangkapan layar', 'required' => false, 'rules' => ['accept' => ['jpg', 'jpeg', 'png', 'pdf'], 'max_kb' => 10240, 'max_files' => 5]],
            ],
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'idempotency_key' => ['required', 'string', 'max:64'],
            'category_key' => ['required', 'string', fn (string $path, mixed $key, callable $fail) => $this->category((string) $key) ?? $fail('Kategori tidak dikenal.')],
            'title' => ['nullable', 'string', 'max:500'],
            'reporter' => ['nullable', 'array'],
            'reporter.*' => ['nullable', 'string', 'max:255'],
            'answers.name' => ['required_without:reporter.name', 'nullable', 'string', 'max:255'],
            'answers.phone' => ['required_without:reporter.phone', 'nullable', 'string', 'max:30'],
            'answers.username' => ['nullable', 'string', 'max:100'],
            'answers.body' => ['required', 'string', 'max:5000'],
            'answers.attachments' => ['nullable', new EvidenceFiles],
        ], [
            'answers.name.required_without' => 'Nama wajib diisi.',
            'answers.phone.required_without' => 'Nomor WhatsApp wajib diisi.',
            'answers.body.required' => 'Isi laporan wajib diisi.',
        ]);
        $stored = $this->media->stageFiles([], EvidenceFiles::from($request->file('answers.attachments')), SupportTicketController::DIRECTORY)['evidence'];

        try {
            $ticket = $this->desk->open(null, [
                'category' => $this->category($input['category_key'])->value,
                'source' => SupportTicket::FROM_HELPDESK,
                'client_request_id' => $input['idempotency_key'],
                'title' => $input['title'] ?? null,
                'body' => $input['answers']['body'],
                'reporter_name' => $input['answers']['name'] ?? $input['reporter']['name'],
                'reporter' => array_filter([...$input['reporter'] ?? [], ...array_filter(['phone' => $input['answers']['phone'] ?? null, 'username' => $input['answers']['username'] ?? null])]),
            ], $stored);
        } catch (Throwable $failure) {
            $this->media->discard($stored);

            throw $failure;
        }

        if (! $ticket->wasRecentlyCreated) {
            $this->media->discard($stored);
        }

        return response()->json(['data' => HelpReport::of($ticket->load('messages'))->snapshot()], $ticket->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'q' => ['sometimes', 'nullable', 'string', 'max:100'],
            'status' => ['sometimes', 'nullable', Rule::in(HelpReport::STATUSES)],
            'refs' => ['sometimes', 'array', 'max:200'],
            'refs.*' => ['string', 'max:100'],
        ]);
        ['page' => $page, 'counts' => $counts] = $this->reports->search(
            $input['q'] ?? null, $input['status'] ?? null, $input['refs'] ?? null, (int) ($input['page'] ?? 1), (int) ($input['per_page'] ?? 25),
        );

        return response()->json([
            'data' => $page->getCollection()->map->forList()->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
                'counts' => $counts,
            ],
        ]);
    }

    public function show(string $ref): JsonResponse
    {
        $report = $this->reports->find($ref) ?? abort(Response::HTTP_NOT_FOUND, 'Laporan tidak ditemukan');

        return response()->json(['data' => $report->snapshot()]);
    }

    private function category(string $key): ?SupportCategory
    {
        return SupportCategory::tryFrom((string) array_search(strtoupper($key), HelpReport::CATEGORY_KEYS, true));
    }
}
