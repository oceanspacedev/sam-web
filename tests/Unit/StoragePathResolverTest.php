<?php

use App\Support\StoragePathResolver;
use Illuminate\Support\Facades\Storage;

it('returns the local disk path without creating a temporary copy', function (): void {
    Storage::fake('public');
    Storage::disk('public')->put('import/sample.csv', "name,code\nToko,OUT-001\n");

    [$localPath, $temporaryPath] = StoragePathResolver::resolveForLocalAccess('public', 'import/sample.csv');

    expect($temporaryPath)->toBeNull()
        ->and($localPath)->toBe(Storage::disk('public')->path('import/sample.csv'))
        ->and(file_get_contents($localPath))->toBe("name,code\nToko,OUT-001\n");
});
