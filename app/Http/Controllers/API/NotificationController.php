<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Notifications\OutletRequestNotification;
use App\Notifications\SupportTicketNotification;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The bell of the app. A task (a decision or a correction someone waits for)
 * stays unread until it is done, so reading it never makes it disappear.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'filter' => ['sometimes', 'nullable', Rule::in(['task'])],
            'cursor' => ['sometimes', 'nullable', 'string'],
            'per_page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $user = $request->user();
        $notifications = $request->input('filter') === 'task' ? $this->openTasks($user) : $this->notifications($user);
        // By cursor: a task that is handled leaves the list, and would shift the next numbered page.
        $page = $notifications->cursorPaginate(min($request->integer('per_page', 20), 50));

        return NotificationResource::collection($page)->additional([
            'meta' => [
                ...$this->meta('berhasil'),
                'pagination' => [
                    'per_page' => $page->perPage(),
                    'next_cursor' => $page->nextCursor()?->encode(),
                ],
            ],
            'errors' => null,
        ])->response();
    }

    public function summary(Request $request): JsonResponse
    {
        return $this->counts($request->user());
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $this->informative($request->user())->whereKey($id)->update(['read_at' => now()]);

        return $this->counts($request->user());
    }

    public function readAll(Request $request): JsonResponse
    {
        $this->informative($request->user())->update(['read_at' => now()]);

        return $this->counts($request->user());
    }

    public function settings(Request $request): JsonResponse
    {
        $settings = $request->validate([
            'whatsapp' => ['sometimes', 'required', 'boolean'],
            'notif_id' => ['sometimes', 'required', 'uuid'],
        ]);
        $user = $request->user();

        if (isset($settings['notif_id'])) {
            DB::transaction(function () use ($user, $settings): void {
                $this->requireOpenSession($user);
                $user->usePushDevice($settings['notif_id']);
            });
        }

        if (isset($settings['whatsapp'])) {
            $user->forceFill(['whatsapp_notifications' => $settings['whatsapp']])->save();
        }

        return response()->json([
            'meta' => $this->meta('Pengaturan notifikasi tersimpan'),
            'data' => new UserResource($user->load(['regions', 'clusters', 'role', 'divisis', 'badanUsahas'])),
            'errors' => null,
        ]);
    }

    /**
     * Signing in and out delete the token before they set the device, and wait
     * for this lock. So a registration that was still running cannot give the
     * phone back to somebody who already left it.
     */
    private function requireOpenSession(User $user): void
    {
        $token = $user->currentAccessToken();

        if ($token instanceof PersonalAccessToken && ! PersonalAccessToken::whereKey($token->getKey())->lockForUpdate()->exists()) {
            throw new AuthenticationException;
        }
    }

    private function notifications(User $user): MorphMany
    {
        return $user->notifications()->whereIn('type', [OutletRequestNotification::TYPE, SupportTicketNotification::TYPE])->orderBy('id');
    }

    private function openTasks(User $user): MorphMany
    {
        return $this->notifications($user)->unread()->whereNotNull('data->task');
    }

    private function informative(User $user): MorphMany
    {
        return $this->notifications($user)->unread()->whereNull('data->task');
    }

    private function counts(User $user): JsonResponse
    {
        return response()->json([
            'meta' => $this->meta('berhasil'),
            'data' => [
                'unread_count' => $this->notifications($user)->unread()->count(),
                'task_count' => $this->openTasks($user)->count(),
            ],
            'errors' => null,
        ]);
    }

    private function meta(string $message): array
    {
        return ['code' => 200, 'status' => 'success', 'message' => $message];
    }
}
