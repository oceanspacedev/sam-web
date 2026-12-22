<?php

use App\Http\Middleware\RateLimitUploads;
use App\Models\OutletRequest;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsOutletLifecycle;
use Tests\TestCase;

uses(TestCase::class, DatabaseTruncation::class, BuildsOutletLifecycle::class);

beforeEach(function (): void {
    if (DB::getDriverName() !== 'mysql') {
        $this->markTestSkipped('Needs MySQL: SQLite takes no row locks.');
    }

    Storage::fake('public');
    Storage::fake('s3');
    $this->withoutMiddleware(RateLimitUploads::class);
    $this->jakarta = $this->orgUnit('JKT');
    $this->outlet = $this->customer($this->jakarta, ['nama_pemilik_outlet' => 'PEMILIK', 'nomer_tlp_outlet' => '0800']);
    $this->sales = $this->requester([$this->jakarta]);
    $this->approver = $this->approver([$this->jakarta]);
});

afterEach(function (): void {
    if (DB::getDriverName() === 'mysql') {
        $this->truncateTablesForAllConnections();
    }
});

/** The tables a call locks rows of, in order, and the first statement of its transaction. */
function lockTrace(Closure $call): array
{
    $trace = ['locks' => [], 'first' => null];
    DB::listen(function ($query) use (&$trace): void {
        if (DB::transactionLevel() === 0) {
            return;
        }

        $trace['first'] ??= $query->sql;

        if (preg_match('/from `(\w+)`.*(for update|for share|lock in share mode)$/s', $query->sql, $match)) {
            $trace['locks'][] = $match[1];
        }
    });
    $call();

    return $trace;
}

test('a decision and a resubmission lock the outlet before the request, as a check-in does', function (): void {
    $id = $this->actingAs($this->sales, 'sanctum')->post('/api/outlet-requests', [
        'type' => 'ADD_DETAIL', 'client_request_id' => (string) Str::uuid(), 'outlet_id' => $this->outlet->id,
        'payload' => [
            'name' => 'Dua', 'alamat_outlet' => 'Jl. Dua 2', 'distric' => 'D2', 'latlong' => '-6.250000,106.850000',
            'region_id' => $this->jakarta['reg']->id, 'cluster_id' => $this->jakarta['clus']->id,
        ],
        ...$this->pointMedia(),
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

    $decision = lockTrace(fn () => $this->actingAs($this->approver, 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/decision", ['action' => 'REVISE', 'reason' => 'Nama'])->assertOk());
    $resubmission = lockTrace(fn () => $this->actingAs($this->sales, 'sanctum')
        ->postJson("/api/outlet-requests/{$id}/resubmit", ['payload' => ['name' => 'Tiga']])->assertOk());

    expect(array_slice($decision['locks'], 0, 2))->toBe(['outlets', 'outlet_requests'])
        ->and(array_slice($resubmission['locks'], 0, 2))->toBe(['outlets', 'outlet_requests']);
});

test('a redirect locks the matched outlet before it reads anything, so it sees a request sent meanwhile', function (): void {
    $register = $this->pendingNoo($this->jakarta, $this->sales, ['latlong' => '-6.250000,106.850000']);
    $noo = OutletRequest::query()->where('register_id', $register->id)->sole();
    $ar = $this->scopedUser([$this->jakarta], ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'Confirm:Register', 'Approve:Register']);

    $trace = lockTrace(fn () => $this->actingAs($ar, 'sanctum')->postJson("/api/outlet-requests/{$noo->id}/decision", [
        'action' => 'REDIRECT', 'reason' => 'Cabang', 'outlet_id' => $this->outlet->id, 'type' => 'ADD_DETAIL',
    ])->assertOk());

    expect($trace['first'])->toContain('from `outlets`')->toEndWith('for update');
});

test('an update from the older app locks the outlet before it reads anything, so it sees a request sent meanwhile', function (): void {
    $trace = lockTrace(fn () => $this->actingAs($this->sales, 'sanctum')->post("/api/outlet/{$this->outlet->id}", [
        'alamat_outlet' => 'Jl. Lain 5', 'poto_depan' => UploadedFile::fake()->image('depan.jpg'),
    ], ['Accept' => 'application/json'])->assertStatus(202));

    expect($trace['first'])->toContain('from `outlets`')->toEndWith('for update')
        ->and(OutletRequest::query()->count())->toBe(1);
});
