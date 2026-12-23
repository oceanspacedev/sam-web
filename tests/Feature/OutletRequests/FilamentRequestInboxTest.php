<?php

use App\Enums\OutletRequestStatus;
use App\Enums\OutletRequestType;
use App\Filament\Resources\ApprovalWorkflows\Pages\ManageApprovalWorkflows;
use App\Filament\Resources\OutletRequests\OutletRequestComparison;
use App\Filament\Resources\OutletRequests\Pages\ListOutletRequests;
use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Models\ApprovalWorkflow;
use App\Models\OutletRequest;
use App\Models\Role;
use App\Services\OutletRequests\OutletRequestEngine;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    Filament::setCurrentPanel('admin');

    $this->unit = $this->orgUnit('INBOX');
    $this->outlet = $this->customer($this->unit, ['kode_outlet' => 'INB-1', 'alamat_outlet' => 'Jl. Lama 1']);
    $this->point = $this->primaryPoint($this->outlet);
    $this->sales = $this->scopedUser([$this->unit], ['ViewAny:Outlet', 'View:Outlet', 'Create:OutletRequest', 'ViewAny:OutletRequest']);
    $this->approver = $this->approver([$this->unit]);
});

function moveRequest($test, string $address = 'Jl. Baru 9'): OutletRequest
{
    return app(OutletRequestEngine::class)->submit($test->sales, [
        'type' => 'UPDATE_DETAIL',
        'outlet_id' => $test->outlet->id,
        'outlet_detail_id' => $test->point->id,
        'reason' => 'Alamat salah ketik',
        'client_request_id' => (string) Str::uuid(),
        'payload' => ['alamat_outlet' => $address],
    ]);
}

test('the inbox lists requests the approver decides and nothing outside the approver scope', function () {
    $request = moveRequest($this);
    $outsider = $this->approver([$this->orgUnit('INBOX_X')]);

    $this->actingAs($this->approver);
    Livewire::test(ListOutletRequests::class)
        ->set('activeTab', 'inbox')
        ->assertCanSeeTableRecords([$request]);

    $this->actingAs($outsider);
    Livewire::test(ListOutletRequests::class)
        ->set('activeTab', 'all')
        ->assertCanNotSeeTableRecords([$request]);

    $this->get(route('filament.admin.resources.outlet-requests.view', $request))->assertNotFound();
});

test('a fresh ASM role cannot decide a closure that defaults to AR', function () {
    $closure = app(OutletRequestEngine::class)->submit($this->sales, [
        'type' => 'CLOSE_OUTLET',
        'outlet_id' => $this->outlet->id,
        'reason' => 'Renovasi',
        'client_request_id' => (string) Str::uuid(),
        'payload' => ['closure_type' => 'TEMPORARY'],
    ]);
    $this->seed([RoleSeeder::class, RolePermissionSeeder::class]);
    $asm = $this->scopedUser([$this->unit], [], Role::where('name', 'ASM')->sole());
    $ar = $this->scopedUser([$this->unit], [], Role::where('name', 'AR')->sole());

    $this->actingAs($asm, 'sanctum')
        ->postJson("/api/outlet-requests/{$closure->id}/decision", ['action' => 'APPROVE'])->assertForbidden();
    expect($asm->can('ApproveAssigned:OutletRequest'))->toBeTrue()
        ->and($asm->can('Approve:OutletRequest'))->toBeFalse();
    $this->actingAs($ar, 'sanctum')
        ->postJson("/api/outlet-requests/{$closure->id}/decision", ['action' => 'APPROVE'])->assertOk();
});

test('an assigned approver sees the configured step in both inboxes and cannot skip AR', function () {
    $asm = $this->scopedUser([$this->unit], ['ApproveAssigned:OutletRequest']);
    $unassigned = moveRequest($this, 'Jl. Baru 8');
    $route = ApprovalWorkflow::create(['request_type' => 'UPDATE_DETAIL', 'is_active' => true]);
    $route->steps()->create(['position' => 1, 'role_id' => $asm->role_id]);
    $route->steps()->create(['position' => 2, 'role_id' => $this->approver->role_id]);
    $assigned = moveRequest($this);

    $this->actingAs($asm);
    Livewire::test(ListOutletRequests::class)
        ->set('activeTab', 'inbox')
        ->assertCanSeeTableRecords([$assigned])
        ->assertCanNotSeeTableRecords([$unassigned]);
    $this->actingAs($asm, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')
        ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $assigned->id);
    $this->postJson("/api/outlet-requests/{$assigned->id}/decision", ['action' => 'APPROVE'])
        ->assertOk()->assertJsonPath('data.status', 'PENDING');
    $this->getJson('/api/outlet-requests?scope=inbox')->assertOk()->assertJsonCount(0, 'data');
    $this->postJson("/api/outlet-requests/{$assigned->id}/decision", ['action' => 'APPROVE'])->assertForbidden();
    $this->postJson("/api/outlet-requests/{$unassigned->id}/decision", ['action' => 'APPROVE'])->assertNotFound();
    expect($this->point->fresh()->alamat_outlet)->toBe('Jl. Lama 1');
    $this->actingAs($this->approver, 'sanctum')
        ->postJson("/api/outlet-requests/{$assigned->id}/decision", ['action' => 'APPROVE'])
        ->assertOk()->assertJsonPath('data.status', 'APPROVED');
});

test('the request page compares old and new data and approves through the engine', function () {
    $request = moveRequest($this);
    $this->actingAs($this->approver);

    Livewire::test(ViewOutletRequest::class, ['record' => $request->id])
        ->assertSee('Jl. Lama 1')
        ->assertSee('Jl. Baru 9')
        ->assertActionVisible('approve')
        ->assertActionHidden('redirect')
        ->assertActionHidden('cancel')
        ->callAction('approve')
        ->assertHasNoActionErrors()
        ->assertSee('Disetujui')
        ->assertDontSee('Menunggu keputusan')
        ->assertActionHidden('approve');

    expect($request->fresh()->status)->toBe(OutletRequestStatus::Approved)
        ->and($this->point->fresh()->alamat_outlet)->toBe('Jl. Baru 9');
});

test('reject and revise need a reason; the requester cancels their own request', function () {
    $rejected = moveRequest($this);
    $this->actingAs($this->approver);

    Livewire::test(ViewOutletRequest::class, ['record' => $rejected->id])
        ->callAction('reject', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($rejected->fresh()->status)->toBe(OutletRequestStatus::Pending);

    Livewire::test(ViewOutletRequest::class, ['record' => $rejected->id])
        ->callAction('reject', data: ['reason' => 'Bukti tidak sesuai']);

    expect($rejected->fresh()->status)->toBe(OutletRequestStatus::Rejected);

    $revised = moveRequest($this);
    Livewire::test(ViewOutletRequest::class, ['record' => $revised->id])
        ->callAction('revise', data: ['reason' => 'Lengkapi foto']);

    expect($revised->fresh()->status)->toBe(OutletRequestStatus::Revision);

    $cancelled = moveRequest($this, 'Jl. Baru 10');
    $this->actingAs($this->sales);

    Livewire::test(ViewOutletRequest::class, ['record' => $cancelled->id])
        ->assertActionHidden('approve')
        ->callAction('cancel', data: ['reason' => 'Salah pilih titik']);

    expect($cancelled->fresh()->status)->toBe(OutletRequestStatus::Cancelled)
        ->and($this->point->fresh()->alamat_outlet)->toBe('Jl. Lama 1');
});

test('a NOO for an existing customer is redirected to Add Point or marked duplicate, never approved as a second master', function () {
    $ar = $this->scopedUser([$this->unit], ['ViewAny:OutletRequest', 'ViewAny:Register', 'View:Register', 'Confirm:Register', 'Approve:Register', 'Reject:Register', 'ViewAny:Outlet']);
    $noo = OutletRequest::query()->where('register_id', $this->pendingNoo($this->unit, $this->sales)->id)->sole();
    $this->actingAs($ar);

    Livewire::test(ViewOutletRequest::class, ['record' => $noo->id])
        ->callAction('redirect', data: [
            'type' => OutletRequestType::AddDetail->value,
            'outlet_id' => $this->outlet->id,
            'limit' => 0,
            'reason' => 'Cabang dari pelanggan lama',
        ])
        ->assertHasNoActionErrors();

    $replacement = $noo->fresh()->replacement;

    expect($noo->fresh()->status)->toBe(OutletRequestStatus::Redirected)
        ->and($replacement->type)->toBe(OutletRequestType::AddDetail)
        ->and($replacement->outlet_id)->toBe($this->outlet->id)
        ->and($replacement->status)->toBe(OutletRequestStatus::Pending);

    $second = OutletRequest::query()->where('register_id', $this->pendingNoo($this->unit, $this->sales)->id)->sole();

    Livewire::test(ViewOutletRequest::class, ['record' => $second->id])
        ->callAction('duplicate', data: ['outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->point->id, 'reason' => 'Sudah terdaftar'])
        ->assertHasNoActionErrors();

    expect($second->fresh()->status)->toBe(OutletRequestStatus::Duplicate)
        ->and($this->outlet->details()->pluck('source_request_id')->all())->toBe([null, $replacement->id]);
});

test('an approval route is configured per type, badan usaha and divisi with decider roles only', function () {
    $admin = $this->scopedUser([$this->unit], ['ViewAny:ApprovalWorkflow', 'Create:ApprovalWorkflow', 'Update:ApprovalWorkflow', 'Delete:ApprovalWorkflow']);
    $asm = Role::create(['name' => 'ASM_'.uniqid(), 'guard_name' => 'web', 'organizational_scope_level' => 'region']);
    $asm->givePermissionTo(Permission::firstOrCreate(['name' => 'ApproveAssigned:OutletRequest', 'guard_name' => 'web']));
    $viewer = Role::create(['name' => 'VIEW_'.uniqid(), 'guard_name' => 'web', 'organizational_scope_level' => 'region']);
    $rule = [
        'request_type' => OutletRequestType::CloseDetail->value,
        'badanusaha_id' => $this->unit['bu']->id,
        'divisi_id' => $this->unit['div']->id,
        'is_active' => true,
    ];
    $this->actingAs($admin);
    $undoRepeaterFake = Repeater::fake();

    Livewire::test(ManageApprovalWorkflows::class)
        ->callAction('create', data: [...$rule, 'steps' => [['role_id' => $viewer->id]]])
        ->assertHasActionErrors();

    Livewire::test(ManageApprovalWorkflows::class)
        ->callAction('create', data: [...$rule, 'steps' => [['role_id' => $asm->id]]])
        ->assertHasNoActionErrors();

    Livewire::test(ManageApprovalWorkflows::class)
        ->callAction('create', data: [...$rule, 'steps' => [['role_id' => $asm->id]]])
        ->assertHasActionErrors(['request_type']);

    $undoRepeaterFake();
    $workflow = ApprovalWorkflow::query()->sole();

    expect($workflow->steps->pluck('role_id')->all())->toBe([$asm->id])
        ->and($workflow->divisi_id)->toBe($this->unit['div']->id);
});

test('a level of the reporting line needs no permission in a route, and a NOO route needs AR', function () {
    $asm = Role::create(['name' => 'ASM_'.uniqid(), 'guard_name' => 'web', 'organizational_scope_level' => 'region']);
    Role::create(['name' => 'SALES_'.uniqid(), 'guard_name' => 'web', 'organizational_scope_level' => 'cluster', 'parent_role_id' => $asm->id]);
    $this->actingAs($this->scopedUser([$this->unit], ['ViewAny:ApprovalWorkflow', 'Create:ApprovalWorkflow']));
    $undoRepeaterFake = Repeater::fake();
    $create = fn (string $type, Role ...$roles) => Livewire::test(ManageApprovalWorkflows::class)->callAction('create', data: [
        'request_type' => $type,
        'badanusaha_id' => $this->unit['bu']->id,
        'divisi_id' => $this->unit['div']->id,
        'is_active' => true,
        'steps' => array_map(fn (Role $role): array => ['role_id' => $role->id], $roles),
    ]);

    $create('CLOSE_DETAIL', $asm)->assertHasNoActionErrors();
    $create('NOO', $asm)->assertHasActionErrors(['steps']);
    $create('NOO', $asm, $this->approver->role)->assertHasNoActionErrors();
    $undoRepeaterFake();

    expect(ApprovalWorkflow::query()->pluck('request_type')->sort()->values()->all())->toBe(['CLOSE_DETAIL', 'NOO']);
});

test('a reopening without extra fields still shows the previous and requested status', function () {
    $request = new OutletRequest([
        'type' => OutletRequestType::ReopenDetail,
        'before' => ['operational_status' => 'ACTIVE', 'detail' => ['operational_status' => 'TEMPORARILY_CLOSED']],
        'payload' => null,
    ]);
    expect(OutletRequestComparison::rows($request))->toBe([[
        'field' => 'Status operasional', 'before' => 'Tutup Sementara', 'after' => 'Aktif', 'changed' => true,
    ]]);

    $request->type = OutletRequestType::ReopenOutlet;
    $request->before = ['operational_status' => 'CLOSED', 'detail' => ['operational_status' => 'TEMPORARILY_CLOSED']];
    expect(OutletRequestComparison::rows($request)[0]['before'])->toBe('Tutup Permanen');
});
