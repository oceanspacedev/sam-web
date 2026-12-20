<?php

namespace App\Helpers;

class SendNotif
{
    public static function sendMessage($content, array $id)
    {
        // Skip external notification calls during tests to keep runs fast and deterministic
        if (app()->environment('testing')) {
            return;
        }

        $appId = config('services.onesignal.app_id');

        $content = [
            'en' => $content,
        ];

        $fields = [
            'app_id' => $appId,
            'include_player_ids' => $id,
            'large_icon' => '@drawable/msilogo',
            'small_icon' => '@drawable/msilogo',
            'contents' => $content,
        ];

        $fields = json_encode($fields);

        $ch = \curl_init();
        \curl_setopt($ch, CURLOPT_URL, 'https://onesignal.com/api/v1/notifications');
        \curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json; charset=utf-8']);
        \curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        \curl_setopt($ch, CURLOPT_HEADER, false);
        \curl_setopt($ch, CURLOPT_POST, true);
        \curl_setopt($ch, CURLOPT_POSTFIELDS, $fields);
        \curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        $response = \curl_exec($ch);

        // Simple error logging without breaking execution
        if ($response === false && app()->environment('local', 'development')) {
            \error_log('OneSignal error: '.\curl_error($ch));
        }

        \curl_close($ch);
    }
}
