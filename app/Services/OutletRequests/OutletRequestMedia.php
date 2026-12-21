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
        $files = [];

        foreach ([...self::PHOTO_FIELDS, 'video'] as $field) {
            if (($file = $request->file($field)) instanceof UploadedFile) {
                $files[$field] = $file;
            }
        }

        return $this->stageFiles($files, EvidenceFiles::from($request->file('evidence')));
    }

    /**
     * Stores files for a request before it is saved; nothing is stored when one fails.
     *
     * @param  array<string, UploadedFile>  $files  by outlet column
     * @param  list<UploadedFile>  $evidence
     * @return array{media: array<string, string>, evidence: list<string>}
     */
    public function stageFiles(array $files, array $evidence = []): array
    {
        $stored = [];

        try {
            $media = [];

            foreach ($files as $field => $file) {
                $media[$field] = $stored[] = $field === 'video'
                    ? $this->files->uploadVideoOptimized($file, 'outlet-video', ['directory' => self::DIRECTORY])
                    : $this->files->uploadImageOptimized($file, 'outlet-photo', [
                        'directory' => self::DIRECTORY,
                        'allowed_mimes' => ['jpg', 'jpeg', 'png'],
                    ]);
            }

            $paths = [];

            foreach ($evidence as $file) {
                $paths[] = $stored[] = $this->files->uploadImageOptimized($file, 'document', [
                    'directory' => self::DIRECTORY,
                    'allowed_mimes' => ['jpg', 'jpeg', 'png', 'pdf'],
                ]);
            }

            return ['media' => $media, 'evidence' => $paths];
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
