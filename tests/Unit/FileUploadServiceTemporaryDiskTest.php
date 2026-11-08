<?php

use App\Services\FileUploadService;

it('keeps temporary uploads on the configured local disk when default storage is s3', function (): void {
    config([
        'filesystems.default' => 's3',
        'filesystems.temporary' => 'public',
    ]);

    $service = new FileUploadService;

    expect($service->disk())->toBe('s3')
        ->and($service->temporaryDisk())->toBe('public');
});
