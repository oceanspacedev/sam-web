<?php

use App\Enums\OperationalStatus;
use App\Exceptions\Api\OutletRequestRuleException;
use App\Models\OutletDetail;
use App\Models\OutletRequest;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\OutletRequests\OutletRequestProposal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/*
 * Two final approvals that close the last two active points must not both
 * pass. On MySQL (REPEATABLE READ) a plain read inside the second approval
 * can return a snapshot taken before the first one committed; the engine
 * therefore decides from the points it read with FOR UPDATE. SQLite has no
 * row locks, so these tests pin that contract: the last-active rule reads
 * the locked rows the engine attached, never a fresh query.
 */
beforeEach(function (): void {
    $this->unit = $this->orgUnit('LOCK');
    $this->outlet = $this->customer($this->unit, ['kode_outlet' => 'LK001']);
    $this->first = $this->primaryPoint($this->outlet);
    $this->second = $this->point($this->outlet, $this->unit);
    $this->sales = $this->requester([$this->unit]);
    $this->ar = $this->approver([$this->unit]);
});

function closePoint($test, OutletDetail $point): OutletRequest
{
    return app(OutletRequestEngine::class)->submit($test->sales, [
        'type' => 'CLOSE_DETAIL',
        'outlet_id' => $test->outlet->id,
        'outlet_detail_id' => $point->id,
        'reason' => 'Tutup',
        'client_request_id' => (string) Str::uuid(),
        'payload' => ['closure_type' => 'PERMANENT'],
    ]);
}

test('the last-active-point rule counts the rows the engine locked, not a fresh read', function () {
    $outlet = $this->outlet->fresh();
    $locked = OutletDetail::query()->where('outlet_id', $outlet->id)->orderBy('id')->get();
    // What the second approval reads with FOR UPDATE once the first committed.
    $locked->firstWhere('id', $this->first->id)->operational_status = OperationalStatus::Closed;
    $outlet->setRelation('details', $locked);

    expect(app(OutletRequestProposal::class)->isLastActiveDetail($outlet, $locked->firstWhere('id', $this->second->id)))->toBeTrue();
});

test('closing the last two active points: the second final approval is refused, one point stays active', function () {
    $closeFirst = closePoint($this, $this->first);
    $closeSecond = closePoint($this, $this->second);
    $engine = app(OutletRequestEngine::class);

    $engine->decide($closeFirst, $this->ar, ['action' => 'APPROVE']);

    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        $queries[] = $query->sql;
    });

    expect(fn () => $engine->decide($closeSecond->fresh(), $this->ar, ['action' => 'APPROVE']))
        ->toThrow(fn (OutletRequestRuleException $refused) => expect($refused->getData()['reason'] ?? null)->toBe('last_active_detail'));

    // The final approval read the points once, as one locked set: no separate existence check.
    $pointReads = collect($queries)->filter(fn (string $sql): bool => str_contains($sql, 'from "outlet_details"'));
    expect($pointReads->filter(fn (string $sql): bool => str_contains($sql, 'exists'))->all())->toBe([]);

    expect($this->outlet->details()->active()->pluck('id')->all())->toBe([$this->second->id])
        ->and($this->outlet->fresh()->operational_status)->toBe(OperationalStatus::Active)
        ->and($closeSecond->fresh()->status->value)->toBe('PENDING');
});
