<?php

use App\Models\User;

beforeEach(function () {
    $this->withoutMiddleware(\App\Http\Middleware\RateLimitUploads::class);
    $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
});

test('requests pass when no minimum version is configured', function () {
    config(['app.min_mobile_version' => null]);

    $this->actingAs(User::factory()->create(), 'sanctum')
        ->getJson('/api/roles')
        ->assertStatus(200);
});

test('requests without a version are told to upgrade', function () {
    config(['app.min_mobile_version' => '2.7.0']);

    $this->actingAs(User::factory()->create(), 'sanctum')
        ->getJson('/api/roles')
        ->assertStatus(426)
        ->assertJsonPath('meta.code', 426)
        ->assertJsonPath('data.minimum_version', '2.7.0')
        ->assertJsonPath('data.current_version', null);
});

test('requests from an older version are told to upgrade', function () {
    config(['app.min_mobile_version' => '2.7.0']);

    $this->actingAs(User::factory()->create(), 'sanctum')
        ->getJson('/api/roles', ['X-App-Version' => '2.6.9'])
        ->assertStatus(426)
        ->assertJsonPath('data.current_version', '2.6.9');
});

test('requests from the minimum version or newer pass', function (string $version) {
    config(['app.min_mobile_version' => '2.7.0']);

    $this->actingAs(User::factory()->create(), 'sanctum')
        ->getJson('/api/roles', ['X-App-Version' => $version])
        ->assertStatus(200);
})->with(['2.7.0', '2.7.1', '2.10.0', '3.0.0']);

test('login from an older version is told to upgrade', function () {
    config(['app.min_mobile_version' => '2.7.0']);

    $this->postJson('/api/login', ['version' => '2.6.0'])->assertStatus(426);
});

test('login sending a new enough version in the body is not blocked', function () {
    config(['app.min_mobile_version' => '2.7.0']);

    expect($this->postJson('/api/login', ['version' => '2.7.0'])->status())->not->toBe(426);
});
