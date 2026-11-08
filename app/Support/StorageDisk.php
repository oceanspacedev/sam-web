<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Throwable;

class StorageDisk
{
    public static function default(): string
    {
        return (string) config('filesystems.default', 'public');
    }

    public static function temporary(): string
    {
        $disk = trim((string) config('filesystems.temporary', ''));

        return $disk !== '' ? $disk : self::default();
    }

    public static function url(?string $path): string
    {
        $relativePath = ltrim((string) ($path ?? ''), '/');
        $suffix = $relativePath !== '' ? '/'.$relativePath : '/';

        try {
            if (self::shouldUseSignedLocalRoute(self::default())) {
                return self::urlFromDisk(self::default(), $relativePath);
            }

            $archiveDisk = self::archiveFallbackDisk(self::default(), $relativePath);

            if ($archiveDisk !== null) {
                return self::archiveUrlFromDisk($archiveDisk, $relativePath);
            }

            return asset('storage'.$suffix);
        } catch (Throwable) {
            return asset('storage'.$suffix);
        }
    }

    protected static function archiveFallbackDisk(string $disk, string $relativePath): ?string
    {
        if ($relativePath === '') {
            return null;
        }

        $sourceDisk = (string) config('filesystems.archive.source_disk', 'public');
        $fallbackDisks = self::archiveFallbackDisksForSource($disk);

        if ($disk !== $sourceDisk || $fallbackDisks === []) {
            return null;
        }

        try {
            if (Storage::disk($sourceDisk)->exists($relativePath)) {
                return null;
            }
        } catch (Throwable) {
            // If the source disk cannot be checked, still try the fallback disks.
        }

        foreach ($fallbackDisks as $fallbackDisk) {
            try {
                if (Storage::disk($fallbackDisk)->exists($relativePath)) {
                    return $fallbackDisk;
                }
            } catch (Throwable) {
                //
            }
        }

        return null;
    }

    protected static function urlFromDisk(string $disk, string $relativePath, ?bool $useTemporaryUrl = null): string
    {
        if ($relativePath !== '' && ($useTemporaryUrl ?? self::shouldUseTemporaryUrl($disk))) {
            try {
                return Storage::disk($disk)->temporaryUrl($relativePath, Carbon::now()->addMinutes(30));
            } catch (Throwable) {
                if (self::shouldUseSignedLocalRoute($disk)) {
                    return URL::temporarySignedRoute(
                        'storage.archive.show',
                        Carbon::now()->addMinutes(30),
                        [
                            'path' => $relativePath,
                            'disk' => $disk,
                        ],
                    );
                }
            }
        }

        return Storage::disk($disk)->url($relativePath);
    }

    protected static function archiveUrlFromDisk(string $disk, string $relativePath): string
    {
        return asset('storage/'.$relativePath);
    }

    protected static function shouldUseTemporaryUrl(string $disk): bool
    {
        $driver = config("filesystems.disks.{$disk}.driver");

        return in_array($driver, ['s3', 'local'], true);
    }

    protected static function shouldUseSignedLocalRoute(string $disk): bool
    {
        return config("filesystems.disks.{$disk}.driver") === 'local'
            && blank(config("filesystems.disks.{$disk}.url"));
    }

    public static function delete(?string $path, ?string $sourceDisk = null): bool
    {
        $relativePath = ltrim((string) ($path ?? ''), '/');

        if ($relativePath === '' || in_array($relativePath, ['-', '0'], true)) {
            return false;
        }

        $sourceDisk ??= self::default();

        $disks = array_values(array_unique(array_filter(array_merge(
            [$sourceDisk],
            self::readDisks(),
        ))));

        $deleted = false;

        foreach ($disks as $disk) {
            try {
                $deleted = Storage::disk($disk)->delete($relativePath) || $deleted;
            } catch (Throwable) {
                //
            }
        }

        return $deleted;
    }

    /**
     * @return array<int, string>
     */
    public static function readDisks(): array
    {
        $default = self::default();
        $sourceDisk = trim((string) config('filesystems.archive.source_disk', 'public'));
        $disks = [$default];

        if ($sourceDisk !== '') {
            $disks[] = $sourceDisk;
        }

        foreach (self::archiveFallbackDisksForSource($sourceDisk !== '' ? $sourceDisk : $default) as $fallbackDisk) {
            $disks[] = $fallbackDisk;
        }

        return array_values(array_unique(array_filter(
            $disks,
            fn (string $disk): bool => $disk !== '',
        )));
    }

    public static function archiveFallbackDisksForSource(string $sourceDisk): array
    {
        $archiveSourceDisk = (string) config('filesystems.archive.source_disk', 'public');

        if ($sourceDisk !== $archiveSourceDisk) {
            return [];
        }

        $fallbacks = config('filesystems.archive.read_fallback', []);
        $fallbackDisks = [];

        if (is_array($fallbacks)) {
            foreach ($fallbacks as $fallback) {
                if (! is_array($fallback) || ! (bool) ($fallback['enabled'] ?? false)) {
                    continue;
                }

                $fallbackDisk = trim((string) ($fallback['disk'] ?? ''));

                if ($fallbackDisk !== '' && $fallbackDisk !== $archiveSourceDisk) {
                    $fallbackDisks[] = $fallbackDisk;
                }
            }
        }

        return array_values(array_unique($fallbackDisks));
    }
}
