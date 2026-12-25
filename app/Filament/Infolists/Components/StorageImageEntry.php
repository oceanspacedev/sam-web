<?php

namespace App\Filament\Infolists\Components;

use App\Support\StorageDisk;
use Filament\Infolists\Components\ImageEntry;
use Illuminate\Database\Eloquent\Model;

class StorageImageEntry extends ImageEntry
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->checkFileExistence(false);
        $this->url(fn (?string $state): ?string => $this->storageUrl($state));
        $this->openUrlInNewTab();
    }

    public function getImageUrl(?string $state = null, ?Model $relatedRecord = null): ?string
    {
        if (filled($state) && ((filter_var($state, FILTER_VALIDATE_URL) !== false) || str($state)->startsWith('data:'))) {
            return $state;
        }

        return $this->storageUrl($state) ?? $this->getDefaultImageUrl();
    }

    protected function storageUrl(?string $state): ?string
    {
        if (blank($state) || in_array($state, ['-', '0'], true)) {
            return null;
        }

        return StorageDisk::url($state);
    }
}
