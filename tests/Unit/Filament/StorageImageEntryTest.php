<?php

use App\Filament\Infolists\Components\StorageImageEntry;
use App\Models\Visit;
use App\Support\StorageDisk;
use Illuminate\Support\Facades\Storage;

it('uses the app storage route for infolist images when the default disk is s3', function (): void {
    Storage::fake('public');
    Storage::fake('s3');

    config([
        'app.url' => 'http://localhost',
        'filesystems.default' => 's3',
        'filesystems.archive.source_disk' => 'public',
        'filesystems.archive.read_fallback' => [
            'nas' => [
                'enabled' => true,
                'disk' => 'nas_sftp',
            ],
            's3' => [
                'enabled' => true,
                'disk' => 's3',
            ],
        ],
    ]);

    Storage::disk('public')->put('vi-photo.jpg', 'photo');

    $entry = StorageImageEntry::make('picture_visit_in');

    expect($entry->getImageUrl('vi-photo.jpg'))
        ->toBe(StorageDisk::url('vi-photo.jpg'))
        ->toBe('http://localhost/storage/vi-photo.jpg')
        ->and($entry->getImageUrl('vi-photo.jpg', new Visit))->toBe('http://localhost/storage/vi-photo.jpg')
        ->and($entry->getImageUrl('-'))->toBeNull()
        ->and($entry->getImageUrl(null))->toBeNull();
});
