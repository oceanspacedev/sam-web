<?php

namespace App\Http\Requests\API\Concerns;

use App\Rules\VideoMimeOrSignature;
use App\Services\RegisterAttributeService;
use Closure;
use Illuminate\Http\UploadedFile;

/**
 * The store video of a registration. App releases up to 2.8.2 have no recorder and send "-" or
 * nothing, so only later releases are held to it. Raise MOBILE_MIN_APP_VERSION to retire them.
 */
trait ValidatesStoreVideo
{
    private const LAST_APP_VERSION_WITHOUT_RECORDER = '2.8.2';

    /**
     * @param  bool  $isMissing  false when the register already holds a video
     * @return list<mixed>
     */
    protected function storeVideoRules(bool $isMissing = true): array
    {
        if ($isMissing && $this->appRecordsVideo()) {
            return ['bail', 'required', 'file', new VideoMimeOrSignature, 'max:51200'];
        }

        return [
            'nullable',
            'max:51200',
            function (string $attribute, mixed $value, Closure $fail): void {
                if ($value instanceof UploadedFile) {
                    (new VideoMimeOrSignature)->validate($attribute, $value, $fail);
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function storeVideoMessages(): array
    {
        return [
            'video.required' => 'Video toko wajib direkam',
            'video.file' => 'Video toko wajib direkam',
            'video.max' => 'Ukuran video maksimal 50MB',
        ];
    }

    private function appRecordsVideo(): bool
    {
        $version = trim((string) $this->header(RegisterAttributeService::APP_VERSION_HEADER));

        return version_compare($version, self::LAST_APP_VERSION_WITHOUT_RECORDER, '>');
    }
}
