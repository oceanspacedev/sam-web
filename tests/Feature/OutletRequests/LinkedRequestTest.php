<?php

use App\Enums\OperationalStatus;
use App\Enums\OutletRequestStatus;
use App\Http\Middleware\RateLimitUploads;
use App\Models\OutletObservation;
use App\Models\OutletRequest;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use Illuminate\Http\UploadedFile;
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

function visitNote($test, $user, $point): int
{
    return $test->actingAs($user, 'sanctum')->post("/api/outlet/{$test->outlet->id}/observations", [
        'outlet_detail_id' => $point->id, 'reason' => 'Toko tutup saat dikunjungi', 'latlong' => '-6.2,106.8',
        'client_request_id' => (string) Str::uuid(), 'evidence' => UploadedFile::fake()->image('tutup.jpg'),
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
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

test('a retry racing the same linked closure gets the winning request id', function () {
    $note = visitNote($this, $this->sales, $this->pointJkt);
    $engine = app(OutletRequestEngine::class);
    $input = [
        'type' => 'CLOSE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointJkt->id,
        'client_request_id' => (string) Str::uuid(), 'observation_id' => $note,
        'reason' => 'Renovasi', 'payload' => ['closure_type' => 'TEMPORARY'],
    ];

    // The other submission finishes between the initial retry lookup and the note lock.
    $startOther = true;
    $winner = null;
    OutletObservation::retrieved(function () use (&$startOther, &$winner, $engine, $input) {
        if ($startOther) {
            $startOther = false;
            $winner = $engine->submit($this->sales, $input);
        }
    });

    $retry = $engine->submit($this->sales, $input);

    expect($retry->id)->toBe($winner->id)
        ->and($retry->wasRecentlyCreated)->toBeFalse()
        ->and(OutletRequest::query()->where('observation_id', $note)->sole()->id)->toBe($winner->id);
});

test('a closure follows up a visit note only for the noted point or the whole outlet, once, and the note closes nothing', function () {
    $noteJkt = visitNote($this, $this->sales, $this->pointJkt);
    $noteBdg = visitNote($this, $this->salesAll, $this->pointBdg);
    $closeJkt = ['type' => 'CLOSE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointJkt->id, 'reason' => 'Tutup', 'payload' => ['closure_type' => 'PERMANENT']];

    linkedRequest($this, $this->sales, [...$closeJkt, 'observation_id' => $noteBdg])->assertStatus(422)->assertJsonPath('data.reason', 'invalid_observation');
    linkedRequest($this, $this->sales, [
        'type' => 'UPDATE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->pointJkt->id,
        'payload' => ['alamat_outlet' => 'Jl. Lain'], 'observation_id' => $noteJkt,
    ])->assertStatus(422)->assertJsonPath('data.reason', 'invalid_observation');

    $closure = linkedRequest($this, $this->sales, [...$closeJkt, 'observation_id' => $noteJkt])
        ->assertCreated()
        ->assertJsonPath('data.observation_id', $noteJkt)
        ->json('data.id');

    expect($this->pointJkt->fresh()->operational_status)->toBe(OperationalStatus::Active)
        ->and(OutletObservation::find($noteJkt)->follow_up_request_id)->toBe($closure);

    $closeOutlet = ['type' => 'CLOSE_OUTLET', 'outlet_id' => $this->outlet->id, 'reason' => 'Tutup semua', 'payload' => ['closure_type' => 'PERMANENT'], 'observation_id' => $noteJkt];
    linkedRequest($this, $this->salesAll, $closeOutlet)->assertStatus(409)->assertJsonPath('data.reason', 'observation_followed_up');

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$closure}/decision", ['action' => 'CANCEL'])->assertOk();

    linkedRequest($this, $this->sales, [...$closeJkt, 'observation_id' => $noteBdg, 'source_request_id' => $closure])
        ->assertStatus(422)->assertJsonPath('data.reason', 'invalid_observation');
    $again = linkedRequest($this, $this->sales, [...$closeJkt, 'source_request_id' => $closure])
        ->assertCreated()
        ->assertJsonPath('data.observation_id', $noteJkt)
        ->json('data.id');

    expect(OutletObservation::find($noteJkt)->follow_up_request_id)->toBe($again)
        ->and($this->pointJkt->fresh()->operational_status)->toBe(OperationalStatus::Active);
});
