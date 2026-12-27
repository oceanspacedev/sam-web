<?php

use App\Enums\OutletRequestStatus;
use App\Http\Middleware\RateLimitUploads;
use App\Models\OutletRequest;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);

    $this->jakarta = $this->orgUnit('JKT');
    $this->bandung = $this->orgUnit('BDG', $this->jakarta['bu'], $this->jakarta['div']);
    $this->outlet = $this->customer($this->jakarta, ['kode_outlet' => 'SJ001']);
    $this->pointJkt = $this->primaryPoint($this->outlet);
    $this->pointBdg = $this->point($this->outlet, $this->bandung, ['name' => 'Gerai Bandung']);
    $this->sales = $this->requester([$this->jakarta]);
    $this->salesAll = $this->requester([$this->jakarta, $this->bandung]);
    $this->ar = $this->approver([$this->jakarta, $this->bandung]);
});

function linkedRequest($test, $user, array $body)
{
    return $test->actingAs($user, 'sanctum')->post('/api/outlet-requests', ['client_request_id' => (string) Str::uuid(), ...$body], ['Accept' => 'application/json']);
}

test('a rejected request is sent again once from history, with its payload, and the original stays as it was', function () {
    $correction = ['type' => 'UPDATE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointJkt->id];
    $sourceId = linkedRequest($this, $this->sales, [...$correction, 'reason' => 'Alamat salah', 'payload' => ['alamat_outlet' => 'Jl. Koreksi 1']])->assertCreated()->json('data.id');

    $this->getJson("/api/outlet-requests/{$sourceId}")->assertOk()->assertJsonPath('data.actions.can_reapply', false);
    linkedRequest($this, $this->sales, [...$correction, 'source_request_id' => $sourceId])->assertStatus(422)->assertJsonPath('data.reason', 'invalid_source');

    $this->actingAs($this->ar, 'sanctum')->postJson("/api/outlet-requests/{$sourceId}/decision", ['action' => 'REJECT', 'reason' => 'Foto kurang jelas'])->assertOk();

    $this->actingAs($this->ar, 'sanctum')->getJson("/api/outlet-requests/{$sourceId}")->assertOk()->assertJsonPath('data.actions.can_reapply', false);
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$sourceId}")->assertOk()->assertJsonPath('data.actions.can_reapply', true);

    linkedRequest($this, $this->salesAll, [...$correction, 'source_request_id' => $sourceId])->assertStatus(422)->assertJsonPath('data.reason', 'invalid_source');
    linkedRequest($this, $this->sales, [...$correction, 'outlet_detail_id' => $this->point($this->outlet, $this->jakarta)->id, 'source_request_id' => $sourceId])
        ->assertStatus(422)->assertJsonPath('data.reason', 'invalid_source');

    $reapplied = linkedRequest($this, $this->sales, [...$correction, 'source_request_id' => $sourceId])
        ->assertCreated()
        ->assertJsonPath('data.status', 'PENDING')
        ->assertJsonPath('data.parent_request_id', $sourceId)
        ->json('data.id');

    expect(OutletRequest::find($reapplied)->payload['alamat_outlet'])->toBe('Jl. Koreksi 1');

    $this->getJson("/api/outlet-requests/{$sourceId}")
        ->assertOk()
        ->assertJsonPath('data.status', 'REJECTED')
        ->assertJsonPath('data.replacement_request_id', $reapplied)
        ->assertJsonPath('data.actions.can_reapply', false);
    linkedRequest($this, $this->sales, [...$correction, 'source_request_id' => $sourceId])->assertStatus(409)->assertJsonPath('data.reason', 'already_reapplied');
});

test('a NOO is never reapplied from history', function () {
    $noo = OutletRequest::query()->where('register_id', $this->pendingNoo($this->jakarta, $this->sales)->id)->sole();
    $noo->forceFill(['status' => OutletRequestStatus::Rejected, 'open_key' => null])->save();

    expect(app(OutletRequestAuthority::class)->actions($this->sales, $noo->fresh())['can_reapply'])->toBeFalse();
});

test('a retry racing the same reapplication gets the winning request id', function () {
    $engine = app(OutletRequestEngine::class);
    $closure = [
        'type' => 'CLOSE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointJkt->id,
        'reason' => 'Renovasi', 'payload' => ['closure_type' => 'TEMPORARY'],
    ];
    $source = $engine->submit($this->sales, [...$closure, 'client_request_id' => (string) Str::uuid()]);
    $engine->decide($source, $this->sales, ['action' => 'CANCEL']);
    $input = [...$closure, 'client_request_id' => (string) Str::uuid(), 'source_request_id' => $source->id];

    $startOther = true;
    $winner = null;
    OutletRequest::retrieved(function () use (&$startOther, &$winner, $engine, $input) {
        if ($startOther) {
            $startOther = false;
            $winner = $engine->submit($this->sales, $input);
        }
    });

    $retry = $engine->submit($this->sales, $input);

    expect($retry->id)->toBe($winner->id)
        ->and($retry->wasRecentlyCreated)->toBeFalse()
        ->and(OutletRequest::query()->where('parent_request_id', $source->id)->sole()->id)->toBe($winner->id);
});
