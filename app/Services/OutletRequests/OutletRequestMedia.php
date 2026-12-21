<?php

namespace App\Services\OutletRequests;

use App\Exceptions\Api\FileUploadException;
use App\Rules\EvidenceFiles;
use App\Services\FileUploadService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Throwable;

/**
 * Stores the files sent with a request before it is decided. Nothing reaches
 * an outlet or point until the final approval copies these paths there.
 * Validation (type, size, signature) happens in the form request first.
 */
class OutletRequestMedia
{
    public const DIRECTORY = 'outlet-requests';

    public const PHOTO_FIELDS = ['poto_shop_sign', 'poto_depan', 'poto_kiri', 'poto_kanan', 'poto_ktp'];

    public function __construct(private FileUploadService $files) {}

    /**
     * @return array{media: array<string, string>, evidence: list<string>}
     */
    public function stage(Request $request): array
    {
        $stored = [];

        try {
            $media = [];

            foreach (self::PHOTO_FIELDS as $field) {
                if ($file = $request->file($field)) {
                    $media[$field] = $stored[] = $this->files->uploadImageOptimized($file, 'outlet-photo', [
                        'directory' => self::DIRECTORY,
                        'allowed_mimes' => ['jpg', 'jpeg', 'png'],
                    ]);
                }
            }

            if (($video = $request->file('video')) instanceof UploadedFile) {
                $media['video'] = $stored[] = $this->files->uploadVideoOptimized($video, 'outlet-video', ['directory' => self::DIRECTORY]);
            }

            $evidence = [];

            foreach (EvidenceFiles::from($request->file('evidence')) as $file) {
                $evidence[] = $stored[] = $this->files->uploadImageOptimized($file, 'document', [
                    'directory' => self::DIRECTORY,
                    'allowed_mimes' => ['jpg', 'jpeg', 'png', 'pdf'],
                ]);
            }

            return ['media' => $media, 'evidence' => $evidence];
        } catch (Throwable $e) {
            $this->discard($stored);

            throw new FileUploadException('Gagal menyimpan lampiran pengajuan');
        }
    }

    /** @param  list<string>  $paths */
    public function discard(array $paths): void
    {
        foreach ($paths as $path) {
            rescue(fn () => $this->files->deleteFile($path), report: false);
        }
    }

    /** @return list<string> */
    public static function paths(array $staged): array
    {
        return [...array_values($staged['media']), ...$staged['evidence']];
    }
}
