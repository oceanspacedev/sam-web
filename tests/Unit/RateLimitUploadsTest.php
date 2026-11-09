<?php

use App\Http\Middleware\RateLimitUploads;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

function uploadRequest(array $files): Request
{
    return Request::create('/api/register', 'POST', [], [], $files);
}

it('treats nested attribute images as uploads', function (): void {
    $middleware = new class extends RateLimitUploads
    {
        public function detects(Request $request): bool
        {
            return $this->hasFileUpload($request);
        }
    };

    expect($middleware->detects(uploadRequest(['attributes' => ['foto_npwp' => UploadedFile::fake()->image('npwp.jpg')]])))->toBeTrue()
        ->and($middleware->detects(uploadRequest(['photo0' => UploadedFile::fake()->image('a.jpg')])))->toBeTrue()
        ->and($middleware->detects(uploadRequest([])))->toBeFalse();
});
