<?php

namespace App\Exceptions\Api;

/**
 * The mobile app release is older than the minimum the API still serves.
 */
class UpgradeRequiredException extends ApiException
{
    protected int $statusCode = 426;

    protected function getDefaultMessage(): string
    {
        return 'Versi aplikasi SAM Anda sudah tidak didukung. Silakan update aplikasi melalui Google Play Store.';
    }
}
