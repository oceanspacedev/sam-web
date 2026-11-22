<?php

namespace App\Http\Middleware;

use App\Exceptions\Api\UpgradeRequiredException;
use App\Services\RegisterAttributeService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects API requests from mobile app releases older than
 * `app.min_mobile_version` with a 426, so the user has to update.
 *
 * The version comes from the `X-App-Version` header, or the `version` field
 * the login requests send. Releases that send neither predate the header and
 * are treated as outdated. Off while the setting is empty.
 */
class EnsureMinimumAppVersion
{
    public function handle(Request $request, Closure $next): Response
    {
        $minimum = config('app.min_mobile_version');

        if (blank($minimum)) {
            return $next($request);
        }

        $version = $request->header(RegisterAttributeService::APP_VERSION_HEADER) ?: $request->input('version');

        if (! is_string($version) || version_compare(trim($version), (string) $minimum, '<')) {
            throw new UpgradeRequiredException(
                "Versi aplikasi SAM Anda sudah tidak didukung. Silakan update ke versi minimal {$minimum} melalui Google Play Store.",
                [
                    'minimum_version' => (string) $minimum,
                    'current_version' => is_string($version) ? trim($version) : null,
                ],
            );
        }

        return $next($request);
    }
}
