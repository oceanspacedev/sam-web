<?php

use App\Exceptions\Api\ForbiddenException;
use App\Filament\Resources\OutletRequests\Pages\ListOutletRequests;
use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Models\ApprovalRequestStep;
use App\Models\ApprovalWorkflow;
use App\Models\OutletRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\OutletRequests\OutletRequestAuthority;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Support\SalesHierarchy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/**
 * Sales → ASM → RGM, with AR beside the line. ASM and RGM work in another
 * area and hold no approval permission, like most of them in real data.
 */
beforeEach(function (): void {
    $this->unit = $this->orgUnit('LINE');
    $elsewhere = $this->orgUnit('LINE_X');
    $this->outlet = $this->customer($this->unit, ['nama_outlet' => 'Toko Garis', 'kode_outlet' => 'LN001', 'nama_pemilik_outlet' => 'PEMILIK', 'nomer_tlp_outlet' => '0800', 'poto_ktp' => 'outlets/ktp.jpg']);
    $this->rgm = $this->requester([$elsewhere]);
    $this->asm = $this->requester([$elsewhere]);
    $this->sales = $this->requester([$this->unit]);
    $this->ar = $this->approver([$this->unit]);
    $this->asm->update(['tm_id' => $this->rgm->id]);
    $this->sales->update(['tm_id' => $this->asm->id]);
});

function askRename($test, ?User $by = null): OutletRequest
{
    return app(OutletRequestEngine::class)->submit($by ?? $test->sales, [
        'type' => 'UPDATE_PROFILE',
        'outlet_id' => $test->outlet->id,
        'client_request_id' => (string) Str::uuid(),
        'payload' => ['nama_outlet' => 'Toko '.Str::random(6)],
    ]);
}

/** @return list<int> what the app lists under Perlu Diproses, checked against what the web lists */
function inboxOf($test, User $user): array
{
    $ids = $test->actingAs($user, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')->assertOk()->json('data.*.id');
    $test->actingAs($user);
    expect(OutletRequest::query()->awaitingDecisionBy($user)->pluck('id')->sort()->values()->all())->toBe(collect($ids)->sort()->values()->all());

    return $ids;
}

/** Pohon Peran as designed: sales below ASM below RGM, with AR outside the tree. */
function placeInRoleTree($test): void
{
    $test->asm->role->update(['parent_role_id' => $test->rgm->role_id]);
    $test->sales->role->update(['parent_role_id' => $test->asm->role_id]);
}

function configureRoute(string $type, User ...$holders): void
{
    $route = ApprovalWorkflow::create(['request_type' => $type, 'is_active' => true]);

    foreach ($holders as $index => $holder) {
        $route->steps()->create(['position' => $index + 1, 'role_id' => $holder->role_id]);
    }
}

/** Lets a superior send requests about the outlet too. */
function worksInArea($test, User $user): void
{
    foreach (['badanUsahas', 'divisis', 'regions', 'clusters'] as $areas) {
        $user->{$areas}()->sync($test->sales->{$areas}()->get()->modelKeys());
    }
}

/** @return list<string> */
function stepsOf(OutletRequest $request): array
{
    return $request->fresh()->currentSteps()->sortBy('position')->map->roleLabel()->values()->all();
}

function approveAs($test, User $user, OutletRequest $request)
{
    return $test->actingAs($user, 'sanctum')->postJson("/api/outlet-requests/{$request->id}/decision", ['action' => 'APPROVE']);
}

test('a request goes to the superior of its requester, also outside the superior\'s own area', function () {
    $request = askRename($this);

    expect(inboxOf($this, $this->asm))->toBe([$request->id])
        ->and(inboxOf($this, $this->rgm))->toBe([])
        ->and(inboxOf($this, $this->ar))->toBe([]);
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$request->id}")
        ->assertJsonPath('data.current_step_label', 'Menunggu '.$this->asm->nama_lengkap.' (atasan)')
        ->assertJsonPath('data.current_role', 'Atasan')
        ->assertJsonPath('data.actions.can_view_outlet', true);
    $this->actingAs($this->asm, 'sanctum')->getJson("/api/outlet-requests/{$request->id}")->assertOk()
        ->assertJsonPath('data.before.nama_outlet', 'Toko Garis')
        ->assertJsonPath('data.actions.can_approve', true)
        ->assertJsonPath('data.actions.can_view_outlet', false);
    approveAs($this, $this->ar, $request)->assertForbidden();
    approveAs($this, $this->rgm, $request)->assertForbidden();

    approveAs($this, $this->asm, $request)->assertOk()->assertJsonPath('data.status', 'APPROVED');
    expect($this->outlet->fresh()->nama_outlet)->toBe($request->payload['nama_outlet']);
});

test('every two days without a decision the next superior may decide too, and AR after the last one', function () {
    $request = askRename($this);
    $label = fn (): string => $request->fresh()->activeStep()->waitingLabel();

    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    expect(inboxOf($this, $this->asm))->toBe([$request->id])
        ->and(inboxOf($this, $this->rgm))->toBe([$request->id])
        ->and(inboxOf($this, $this->ar))->toBe([])
        ->and($label())->toBe("Menunggu {$this->asm->nama_lengkap} (atasan) atau {$this->rgm->nama_lengkap} (atasan)");

    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    expect(inboxOf($this, $this->ar))->toBe([$request->id])
        ->and($label())->toEndWith('atau AR');
    approveAs($this, $this->ar, $request)->assertOk()->assertJsonPath('data.status', 'APPROVED');
});

test('a superior who left is replaced by the next one, also for requests already waiting', function () {
    $request = askRename($this);
    $this->asm->delete();

    expect(inboxOf($this, $this->rgm))->toBe([$request->id])
        ->and(app(OutletRequestAuthority::class)->hasEligibleDecider($request->fresh()))->toBeTrue();
    approveAs($this, $this->rgm, $request)->assertOk();
});

test('a new superior takes over what still waits', function () {
    $request = askRename($this);
    $this->sales->update(['tm_id' => $this->rgm->id]);

    expect(inboxOf($this, $this->asm))->toBe([])
        ->and(inboxOf($this, $this->rgm))->toBe([$request->id]);
});

test('a superior replaced while they were deciding decides nothing any more', function () {
    $request = askRename($this);
    expect(app(OutletRequestAuthority::class)->decidableStep($this->asm, $request))->not->toBeNull();
    DB::table('users')->where('id', $this->sales->id)->update(['tm_id' => $this->rgm->id]);

    expect(fn () => app(OutletRequestEngine::class)->decide($request, $this->asm, ['action' => 'APPROVE']))
        ->toThrow(ForbiddenException::class);
    expect($request->fresh()->status->value)->toBe('PENDING');
});

test('AR decides for a requester without a superior', function () {
    $this->sales->update(['tm_id' => $this->sales->id]);
    $request = askRename($this);

    expect(inboxOf($this, $this->ar))->toBe([$request->id])
        ->and($request->activeStep()->waitingLabel())->toBe('Menunggu AR');
    approveAs($this, $this->ar, $request)->assertOk();
});

test('a NOO still goes to AR, and a configured route still wins over the superior', function () {
    $this->pendingNoo($this->unit, $this->sales);
    expect(inboxOf($this, $this->asm))->toBe([]);

    $route = ApprovalWorkflow::create(['request_type' => 'UPDATE_PROFILE', 'is_active' => true]);
    $route->steps()->create(['position' => 1, 'role_id' => $this->ar->role_id]);
    $request = askRename($this);

    $superAdmin = $this->scopedUser([], [], Role::firstOrCreate(
        ['name' => config('filament-shield.super_admin.name')],
        ['guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'all'],
    ));

    expect(inboxOf($this, $this->asm))->toBe([])
        ->and(inboxOf($this, $this->ar))->toBe([$request->id])
        ->and(inboxOf($this, $superAdmin))->not->toContain($request->id)->toHaveCount(1);
    approveAs($this, $superAdmin, $request)->assertForbidden();
});

test('a returned request goes back to the superior, and nobody decides their own', function () {
    $request = askRename($this);
    app(OutletRequestEngine::class)->decide($request, $this->asm, ['action' => 'REVISE', 'reason' => 'Salah ketik']);
    app(OutletRequestEngine::class)->resubmit($request->fresh(), $this->sales, ['payload' => ['nama_outlet' => 'Toko Betul']]);
    expect(inboxOf($this, $this->asm))->toBe([$request->id]);

    $this->rgm->update(['tm_id' => $this->sales->id]);
    expect(inboxOf($this, $this->sales))->toBe([]);
});

test('a request returned to somebody who left goes back to the superior, who approves or rejects it', function (string $action, string $status, ?string $reason) {
    $request = askRename($this);
    $colleague = $this->requester([$this->unit]);
    $again = fn () => $this->actingAs($colleague, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id,
        'client_request_id' => (string) Str::uuid(), 'payload' => ['nama_outlet' => $request->payload['nama_outlet']],
    ]);
    app(OutletRequestEngine::class)->decide($request, $this->asm, ['action' => 'REVISE', 'reason' => 'Salah ketik']);
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Kembali ke pemeriksa: 0')->assertSuccessful();
    expect($request->fresh()->status->value)->toBe('REVISION');

    $this->sales->delete();
    $again()->assertStatus(409)->assertJsonPath('data.reason', 'already_requested');
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Kembali ke pemeriksa: 1')->assertSuccessful();
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Kembali ke pemeriksa: 0')->assertSuccessful();

    expect(inboxOf($this, $this->asm))->toBe([$request->id])->and(inboxOf($this, $this->rgm))->toBe([]);
    $decide = fn (string $action) => $this->actingAs($this->asm, 'sanctum')
        ->postJson("/api/outlet-requests/{$request->id}/decision", ['action' => $action, 'reason' => 'Sudah dicek']);
    $this->actingAs($this->asm, 'sanctum')->getJson("/api/outlet-requests/{$request->id}")->assertOk()
        ->assertJsonPath('data.actions.can_approve', true)
        ->assertJsonPath('data.actions.can_reject', true)
        ->assertJsonPath('data.actions.can_revise', false);
    $decide('REVISE')->assertStatus(422)->assertJsonPath('data.reason', 'requester_left');
    $decide($action)->assertOk()->assertJsonPath('data.status', $status);
    expect($again()->json('data.reason'))->toBe($reason);
})->with([
    'rejected, so a colleague can send it' => ['REJECT', 'REJECTED', null],
    'approved, so there is nothing left to change' => ['APPROVE', 'APPROVED', 'no_change'],
]);

test('a request returned at a later step keeps the approvals it had when its requester leaves', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm, $this->rgm);
    $request = askRename($this);
    approveAs($this, $this->asm, $request)->assertOk();
    app(OutletRequestEngine::class)->decide($request->fresh(), $this->rgm, ['action' => 'REVISE', 'reason' => 'Salah ketik']);
    $this->sales->delete();
    $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();

    expect(inboxOf($this, $this->asm))->toBe([])->and(inboxOf($this, $this->rgm))->toBe([$request->id]);
    approveAs($this, $this->rgm, $request)->assertOk()->assertJsonPath('data.status', 'APPROVED');
});

test('a loop in the reporting line ends, and leads to the others in it once', function () {
    $this->rgm->update(['tm_id' => $this->sales->id]);

    expect(app(SalesHierarchy::class)->superiorIds($this->sales->id))->toBe([$this->asm->id, $this->rgm->id])
        ->and(app(SalesHierarchy::class)->superiorIds($this->rgm->id))->toBe([$this->sales->id, $this->asm->id]);
});

test('the superior decides in SAM Web with a role that holds no permission at all', function () {
    $this->asm->role->syncPermissions([]);
    $this->asm = $this->asm->fresh();
    $request = askRename($this);
    $stranger = askRename($this, $this->requester([$this->unit]));
    $this->actingAs($this->asm);

    Livewire::test(ListOutletRequests::class)->set('activeTab', 'inbox')
        ->assertCanSeeTableRecords([$request])->assertCanNotSeeTableRecords([$stranger]);
    Livewire::test(ViewOutletRequest::class, ['record' => $request->id])
        ->assertOk()->callAction('approve')->assertHasNoActionErrors();

    expect($request->fresh()->status->value)->toBe('APPROVED');
});

test('the reporting line opens nothing outside the area that it does not decide itself', function () {
    $noo = OutletRequest::query()->where('register_id', $this->pendingNoo($this->unit, $this->sales)->id)->sole();
    $route = ApprovalWorkflow::create(['request_type' => 'UPDATE_PROFILE', 'is_active' => true]);
    $route->steps()->create(['position' => 1, 'role_id' => $this->asm->role_id]);
    $this->asm->role->givePermissionTo(Permission::firstOrCreate(['name' => OutletRequestAuthority::DECIDE_ASSIGNED, 'guard_name' => 'web']));
    $this->asm = $this->asm->fresh();
    $configured = askRename($this);

    foreach ([$noo, $configured] as $request) {
        $this->actingAs($this->asm, 'sanctum')->getJson("/api/outlet-requests/{$request->id}")->assertNotFound();
        approveAs($this, $this->asm, $request)->assertNotFound();
    }
    $this->actingAs($this->asm, 'web');
    Livewire::test(ListOutletRequests::class)->set('activeTab', 'all')->assertCanNotSeeTableRecords([$noo, $configured]);
    expect(OutletRequest::query()->visibleTo($this->asm)->count())->toBe(0);
});

test('a configured ASM step goes to the ASM of the requester, not to every ASM in the area', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm, $this->ar);
    $otherAsm = $this->scopedUser([$this->unit], [OutletRequestAuthority::DECIDE_ASSIGNED], $this->asm->role);
    $this->asm->role->revokePermissionTo(OutletRequestAuthority::DECIDE_ASSIGNED);
    $request = askRename($this);

    expect(stepsOf($request))->toBe([$this->asm->role->name, $this->ar->role->name])
        ->and(inboxOf($this, $this->asm))->toBe([$request->id])
        ->and(inboxOf($this, $otherAsm->fresh()))->toBe([])
        ->and(inboxOf($this, $this->rgm))->toBe([])
        ->and(inboxOf($this, $this->ar))->toBe([]);
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet-requests/{$request->id}")
        ->assertJsonPath('data.current_step_label', 'Menunggu '.$this->asm->nama_lengkap.' (atasan)');
    approveAs($this, $otherAsm->fresh(), $request)->assertNotFound();

    app(OutletRequestEngine::class)->decide($request->fresh(), $this->asm, ['action' => 'REVISE', 'reason' => 'Salah ketik']);
    app(OutletRequestEngine::class)->resubmit($request->fresh(), $this->sales, ['payload' => ['nama_outlet' => 'Toko Betul']]);
    expect(inboxOf($this, $this->asm))->toBe([$request->id]);
    approveAs($this, $this->asm, $request)->assertOk()->assertJsonPath('data.status', 'PENDING');
    expect(inboxOf($this, $this->ar))->toBe([$request->id]);
    approveAs($this, $this->ar, $request)->assertOk()->assertJsonPath('data.status', 'APPROVED');
});

test('a level nobody holds goes to the next superior up, and steps of one person become one', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm, $this->rgm, $this->ar);
    [$asm, $rgm, $ar] = [$this->asm->role->name, $this->rgm->role->name, $this->ar->role->name];
    expect(stepsOf(askRename($this)))->toBe([$asm, $rgm, $ar]);

    $this->sales->update(['tm_id' => $this->rgm->id]);
    $underRgm = askRename($this);
    expect(stepsOf($underRgm))->toBe([$rgm, $ar])
        ->and(inboxOf($this, $this->rgm))->toContain($underRgm->id);

    $this->sales->update(['tm_id' => $this->ar->id]);
    expect(stepsOf(askRename($this)))->toBe([$ar]);

    $this->sales->update(['tm_id' => null]);
    expect(stepsOf(askRename($this)))->toBe([$ar]);

    worksInArea($this, $this->asm);
    expect(stepsOf(askRename($this, $this->asm->fresh())))->toBe([$rgm, $ar]);
});

test('a route that ends at a level nobody holds is decided by AR', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm);
    $this->sales->update(['tm_id' => null]);
    $request = askRename($this);

    expect(stepsOf($request))->toBe(['AR'])->and(inboxOf($this, $this->ar))->toBe([$request->id]);
    approveAs($this, $this->ar, $request)->assertOk()->assertJsonPath('data.status', 'APPROVED');
});

test('a configured level that waits goes up the reporting line, and to AR last', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm);
    $request = askRename($this);

    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    expect(inboxOf($this, $this->rgm))->toBe([$request->id])->and(inboxOf($this, $this->ar))->toBe([]);
    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    expect(inboxOf($this, $this->ar))->toBe([$request->id]);
});

test('a TM decides whatever their role is, because the structure differs per divisi', function () {
    placeInRoleTree($this);
    $seniorAsm = $this->scopedUser([$this->unit], [], $this->asm->role);
    $seniorAsm->update(['tm_id' => $this->rgm->id]);
    $this->asm->update(['tm_id' => $seniorAsm->id]);
    worksInArea($this, $this->asm);
    $request = askRename($this, $this->asm->fresh());

    expect(inboxOf($this, $seniorAsm))->toBe([$request->id])
        ->and(inboxOf($this, $this->rgm))->toBe([]);
});

test('a level is the superior who holds that role, also for a role outside the role tree', function () {
    placeInRoleTree($this);
    $chief = $this->scopedUser([$this->unit], []);
    $lead = $this->scopedUser([$this->unit], [], Role::create(['name' => 'ASC_'.uniqid(), 'guard_name' => 'web', 'organizational_scope_level' => 'cluster', 'parent_role_id' => $this->asm->role_id]));
    $this->rgm->update(['tm_id' => $chief->id]);
    $lead->update(['tm_id' => $this->asm->id]);
    $this->sales->update(['tm_id' => $lead->id]);
    $line = fn (?User $level = null): array => app(SalesHierarchy::class)->deciderIds($this->sales->id, $level?->role_id);

    expect($line())->toBe([$lead->id, $this->asm->id, $this->rgm->id, $chief->id])
        ->and($line($lead))->toBe($line())
        ->and($line($this->asm))->toBe([$this->asm->id, $this->rgm->id, $chief->id])
        ->and($line($chief))->toBe([$chief->id]);

    $this->rgm->update(['tm_id' => null]);
    expect($line($chief))->toBe([]);

    $this->sales->update(['tm_id' => $chief->id]);
    expect($line($this->asm))->toBe([$chief->id]);
});

test('a route that ends at the requester\'s own level takes effect at once, on their name', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm);
    worksInArea($this, $this->asm);
    $id = $this->actingAs($this->asm->fresh(), 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $this->outlet->id, 'client_request_id' => (string) Str::uuid(), 'payload' => ['nama_outlet' => 'Toko ASM'],
    ])->assertCreated()->assertJsonPath('data.status', 'APPROVED')
        ->assertJsonPath('data.steps.0.role', $this->asm->role->name)
        ->assertJsonPath('data.steps.0.actor_name', $this->asm->nama_lengkap)
        ->assertJsonPath('data.steps.0.reason', OutletRequestEngine::OWN_DECISION)
        ->json('data.id');

    expect($this->outlet->fresh()->nama_outlet)->toBe('Toko ASM')
        ->and(OutletRequest::find($id)->events()->reorder('id')->pluck('event')->all())->toBe(['SUBMITTED', 'APPROVED'])
        ->and($this->asm->notifications()->count())->toBe(0);
    $this->actingAs($this->rgm, 'sanctum')->getJson("/api/outlet-requests/{$id}")->assertOk()
        ->assertJsonPath('data.history.0.actor_name', $this->asm->nama_lengkap);

    expect(inboxOf($this, $this->asm))->toBe([]);
    $fromSales = askRename($this);
    expect($fromSales->status->value)->toBe('PENDING')->and(inboxOf($this, $this->asm))->toBe([$fromSales->id]);
});

test('a requester above the last level decides too, but never the step of AR', function () {
    placeInRoleTree($this);
    configureRoute('UPDATE_PROFILE', $this->asm);
    configureRoute('CLOSE_OUTLET', $this->asm, $this->ar);
    worksInArea($this, $this->rgm);

    expect(askRename($this, $this->rgm->fresh())->status->value)->toBe('APPROVED');
    $close = app(OutletRequestEngine::class)->submit($this->rgm->fresh(), [
        'type' => 'CLOSE_OUTLET', 'outlet_id' => $this->outlet->id, 'client_request_id' => (string) Str::uuid(),
        'reason' => 'Usaha berhenti', 'payload' => ['closure_type' => 'PERMANENT'],
    ], evidence: ['bukti.jpg']);
    expect($close->status->value)->toBe('PENDING')->and(stepsOf($close))->toBe([$this->ar->role->name]);
});

test('AR sets the code of a NOO whether the ASM of the sales decides before or after', function (bool $asmFirst) {
    placeInRoleTree($this);
    configureRoute('NOO', ...($asmFirst ? [$this->asm, $this->ar] : [$this->ar, $this->asm]));
    $noo = OutletRequest::query()->where('register_id', $this->pendingNoo($this->unit, $this->sales)->id)->sole();
    $asmApproves = fn () => approveAs($this, $this->asm, $noo)->assertOk();
    $can = fn (User $user, string $action) => $this->actingAs($user, 'sanctum')->getJson("/api/outlet-requests/{$noo->id}")->json("data.actions.{$action}");

    if ($asmFirst) {
        expect($can($this->asm, 'can_set_code'))->toBeFalse()->and(inboxOf($this, $this->asm))->toBe([$noo->id]);
        $asmApproves()->assertJsonPath('data.status', 'PENDING');
    }

    expect($can($this->ar, 'can_set_code'))->toBeTrue();
    approveAs($this, $this->ar, $noo)->assertStatus(422)->assertJsonPath('data.reason', 'code_required');
    app(OutletRequestEngine::class)->setCommercialTerms($noo->fresh(), $this->ar, 'GARIS-9', 5_000_000);
    approveAs($this, $this->ar, $noo)->assertOk();

    if (! $asmFirst) {
        expect($can($this->asm, 'can_set_code'))->toBeFalse();
        $asmApproves();
    }

    expect($noo->fresh()->status->value)->toBe('APPROVED')
        ->and($noo->fresh()->outlet->kode_outlet)->toBe('GARIS-9');
})->with([true, false]);
