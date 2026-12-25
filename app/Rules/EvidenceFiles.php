<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;

/**
 * Evidence sent as one file or as a list (`evidence` or `evidence[]`):
 * at most five jpg, png or pdf files of 10 MB each, checked by extension
 * and by detected content type.
 */
class EvidenceFiles implements ValidationRule
{
    private const MAX_FILES = 5;

    private const MAX_KILOBYTES = 10240;

    private const TYPES = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'pdf' => 'application/pdf'];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $files = is_array($value) ? array_values($value) : [$value];

        if (count($files) > self::MAX_FILES) {
            $fail('Maksimal '.self::MAX_FILES.' berkas bukti.');

            return;
        }

        foreach ($files as $file) {
            $extension = $file instanceof UploadedFile ? strtolower($file->getClientOriginalExtension()) : null;

            if (! $file instanceof UploadedFile
                || ! $file->isValid()
                || ! isset(self::TYPES[$extension])
                || $file->getMimeType() !== self::TYPES[$extension]
                || $file->getSize() > self::MAX_KILOBYTES * 1024) {
                $fail('Bukti harus berupa jpg, png, atau pdf maksimal 10MB.');

                return;
            }
        }
    }

    /** @return list<UploadedFile> */
    public static function from(mixed $files): array
    {
        return array_values(array_filter(is_array($files) ? $files : [$files], fn ($file) => $file instanceof UploadedFile));
    }
}
