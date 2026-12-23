<?php

namespace App\Helpers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class SendNotif
{
    /**
     * Sends a push through OneSignal. Never throws: false means it was not accepted.
     *
     * @param  array<int, string|null>  $id  OneSignal subscription ids; the app's "fallback-" placeholders are skipped
     * @param  array<string, string|int>  $data  read by the app when the push arrives or is opened, e.g. ['route' => '/outlet-requests/1']
     */
    public static function sendMessage($content, array $id, ?string $title = null, array $data = [], ?string $idempotencyKey = null): bool
    {
        $id = array_values(array_unique(array_filter($id, Str::isUuid(...))));

        if ($id === []) {
            return true;
        }

        $key = trim((string) config('services.onesignal.api_key'));
        $fields = array_filter([
            'app_id' => config('services.onesignal.app_id'),
            'large_icon' => '@drawable/msilogo',
            'small_icon' => '@drawable/msilogo',
            'headings' => $title === null ? null : ['en' => $title],
            'contents' => ['en' => $content],
            'data' => $data,
            'idempotency_key' => $idempotencyKey,
        ]);

        try {
            // OneSignal documents only calls with a key. Without one this stays the call SAM has always made.
            $response = $key === ''
                ? Http::timeout(15)->connectTimeout(5)->post('https://onesignal.com/api/v1/notifications', [...$fields, 'include_player_ids' => $id])
                : Http::timeout(15)->connectTimeout(5)->withHeaders(['Authorization' => 'Key '.$key])
                    ->post('https://api.onesignal.com/notifications', [...$fields, 'target_channel' => 'push', 'include_subscription_ids' => $id]);
        } catch (ConnectionException $exception) {
            Log::warning('OneSignal tidak terjangkau.', ['message' => $exception->getMessage()]);

            return false;
        }

        // Also answered with status 200: devices that no longer receive push.
        if ($response->failed() || $response->json('errors')) {
            Log::warning('OneSignal menolak sebagian atau seluruh push.', [
                'status' => $response->status(),
                'errors' => $response->json('errors'),
            ]);
        }

        return $response->successful();
    }
}
