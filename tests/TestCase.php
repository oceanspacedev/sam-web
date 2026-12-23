<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'filesystems.default' => 'public',
            'filesystems.temporary' => 'public',
        ]);

        Http::fake(['*onesignal.com/*' => Http::response(['id' => 'push'])]);
    }
}
