<?php

use App\Enums\OutletRequestStatus;
use App\Filament\Resources\Registers\NooApproval;
use App\Filament\Resources\Registers\Pages\ListRegisters;
use App\Filament\Resources\Registers\Pages\ViewRegister;
use App\Models\Outlet;
use App\Models\OutletRequest;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    Storage::fake('public');
    Storage::fake('s3');
    Bus::fake();
    Filament::setCurrentPanel('admin');

    $this->unit = $this->orgUnit('FNOO');
    $this->sales = $this->requester([$this->unit]);
    $this->ar = $this->scopedUser([$this->unit], [
        'ViewAny:Register', 'View:Register', 'Confirm:Register', 'Approve:Register', 'Reject:Register',
    ]);
});

test('AR sets code and limit and approves a NOO from the register list in one action', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    $this->actingAs($this->ar);

    Livewire::test(ListRegisters::class, ['activeTab' => 'pending'])
        ->callTableAction('approve', $register, data: ['kode_outlet' => 'NEW-001', 'checked_kode_outlet' => 'NEW-001', 'limit' => 5000000])
        ->assertHasNoTableActionErrors();

    $request = OutletRequest::query()->where('register_id', $register->id)->sole();
    $outlet = Outlet::query()->where('register_id', $register->id)->sole();

    expect($request->status)->toBe(OutletRequestStatus::Approved)
        ->and($request->allSteps->pluck('actor_id')->unique()->all())->toBe([$this->ar->id])
        ->and($outlet->kode_outlet)->toBe('NEW-001')
        ->and((int) $outlet->limit)->toBe(5000000)
        ->and($register->refresh()->status)->toBe('APPROVED')
        ->and($outlet->details()->count())->toBe(1);
});

test('a used code is refused with the existing master named, never a -CB code', function () {
    $existing = $this->customer($this->unit, ['kode_outlet' => 'USED-1', 'nama_outlet' => 'TOKO LAMA']);
    $register = $this->pendingNoo($this->unit, $this->sales, ['nama_outlet' => 'TOKO LAMA']);
    $this->actingAs($this->ar);

    $check = NooApproval::codeCheck($register, 'USED-1');

    expect($check['available'])->toBeFalse()
        ->and($check['existing_outlet_id'])->toBe($existing->id)
        ->and($check['message'])->toContain('TOKO LAMA')->toContain('Duplikat')->not->toContain('-CB')
        ->and(NooApproval::codeCheck($register, 'FREE-1')['available'])->toBeTrue();

    Livewire::test(ListRegisters::class, ['activeTab' => 'pending'])
        ->callTableAction('approve', $register, data: ['kode_outlet' => 'USED-1', 'checked_kode_outlet' => 'USED-1', 'limit' => 1000])
        ->assertNotified('Keputusan ditolak sistem');

    expect(Outlet::query()->count())->toBe(1)
        ->and(Outlet::query()->where('kode_outlet', 'like', 'USED-1-CB%')->exists())->toBeFalse()
        ->and($register->refresh()->status)->toBe('PENDING')
        ->and(OutletRequest::query()->where('register_id', $register->id)->value('status'))->toBe(OutletRequestStatus::Pending);
});

test('the code must be checked again after it changes', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    $this->actingAs($this->ar);

    Livewire::test(ListRegisters::class, ['activeTab' => 'pending'])
        ->callTableAction('approve', $register, data: ['kode_outlet' => 'NEW-2', 'checked_kode_outlet' => 'NEW-1', 'limit' => 1000])
        ->assertNotified('Keputusan ditolak sistem');

    expect(Outlet::query()->count())->toBe(0);
});

test('each step needs its own permission: approve-only users wait for the confirmation', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    $approveOnly = $this->scopedUser([$this->unit], ['ViewAny:Register', 'View:Register', 'Approve:Register']);
    $confirmOnly = $this->scopedUser([$this->unit], ['ViewAny:Register', 'View:Register', 'Confirm:Register']);

    $this->actingAs($approveOnly);
    Livewire::test(ListRegisters::class, ['activeTab' => 'pending'])->assertTableActionHidden('approve', $register);

    $this->actingAs($confirmOnly);
    Livewire::test(ListRegisters::class, ['activeTab' => 'pending'])
        ->callTableAction('approve', $register, data: ['kode_outlet' => 'STEP-1', 'checked_kode_outlet' => 'STEP-1', 'limit' => 1000])
        ->assertHasNoTableActionErrors();

    expect($register->refresh()->status)->toBe('CONFIRMED')
        ->and(Outlet::query()->count())->toBe(0);

    $this->actingAs($approveOnly);
    Livewire::test(ViewRegister::class, ['record' => $register->id])
        ->assertActionVisible('approve')
        ->callAction('approve')
        ->assertHasNoActionErrors();

    expect($register->refresh()->status)->toBe('APPROVED')
        ->and(Outlet::query()->where('kode_outlet', 'STEP-1')->exists())->toBeTrue();
});

test('requesters and users outside the NOO scope cannot decide it', function () {
    $register = $this->pendingNoo($this->unit, $this->ar);
    $elsewhere = $this->scopedUser([$this->orgUnit('FNOO_OTHER')], ['ViewAny:Register', 'View:Register', 'Confirm:Register', 'Approve:Register', 'Reject:Register']);

    $this->actingAs($this->ar);

    expect(NooApproval::canApprove($register))->toBeFalse()
        ->and(NooApproval::canReject($register))->toBeFalse();

    $this->actingAs($elsewhere);

    expect(NooApproval::canApprove($register))->toBeFalse()
        ->and(NooApproval::canReject($register))->toBeFalse();
});

test('rejecting from the register page closes the request with the reason', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    $this->actingAs($this->ar);

    Livewire::test(ViewRegister::class, ['record' => $register->id])
        ->callAction('reject', data: ['alasan' => 'Foto buram'])
        ->assertHasNoActionErrors();

    $request = OutletRequest::query()->where('register_id', $register->id)->sole();

    expect($request->status)->toBe(OutletRequestStatus::Rejected)
        ->and($register->refresh()->status)->toBe('REJECTED')
        ->and($register->keterangan)->toBe('Foto buram');
});

test('bulk approve decides confirmed NOOs and skips those still waiting for code and limit', function () {
    $confirmOnly = $this->scopedUser([$this->unit], ['ViewAny:Register', 'View:Register', 'Confirm:Register']);
    $waiting = $this->pendingNoo($this->unit, $this->sales);
    $confirmed = $this->pendingNoo($this->unit, $this->sales);
    $this->actingAs($confirmOnly);
    NooApproval::approve($confirmed, ['kode_outlet' => 'BULK-1', 'checked_kode_outlet' => 'BULK-1', 'limit' => 1000]);

    $legacyConfirmed = $this->pendingNoo($this->unit, $this->sales, [
        'status' => 'CONFIRMED', 'kode_outlet' => 'LEGACY-1', 'limit' => 2000, 'confirmed_by_id' => $confirmOnly->id, 'confirmed_at' => now(),
    ]);

    $this->actingAs($this->ar);

    Livewire::test(ListRegisters::class)
        ->set('activeTab', 'pending')
        ->assertTableBulkActionVisible('bulk_approve')
        ->callTableBulkAction('bulk_approve', [$waiting])
        ->assertNotified('1 data dilewati');

    Livewire::test(ListRegisters::class)
        ->set('activeTab', 'confirmed')
        ->callTableBulkAction('bulk_approve', [$confirmed, $legacyConfirmed])
        ->assertNotified('2 register disetujui');

    expect($waiting->refresh()->status)->toBe('PENDING')
        ->and($confirmed->refresh()->status)->toBe('APPROVED')
        ->and($legacyConfirmed->refresh()->status)->toBe('APPROVED')
        ->and(Outlet::query()->pluck('kode_outlet')->sort()->values()->all())->toBe(['BULK-1', 'LEGACY-1'])
        ->and(OutletRequest::query()->where('register_id', $legacyConfirmed->id)->value('route'))->toBe(OutletRequest::ROUTE_LEGACY);
});

test('a branch code is unavailable at the NOO code check even before it has ever been used', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    $master = $this->customer($this->unit, ['kode_outlet' => 'QA101']);
    $check = NooApproval::codeCheck($register, ' qa101-cb12 ');

    expect($check['available'])->toBeFalse()
        ->and($check['existing_outlet_id'])->toBe($master->id)
        ->and($check['message'])->toContain('Tambah Cabang');
});

test('the register result follows the matched master only inside the reviewer scope', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    $master = $this->customer($this->unit, ['kode_outlet' => 'IN-SCOPE']);
    $outside = $this->customer($this->orgUnit('FNOO_2'), ['kode_outlet' => 'OUT-OF-SCOPE']);
    $this->actingAs($this->ar);
    $register->forceFill(['status' => 'APPROVED', 'matched_outlet_id' => $master->id])->saveQuietly();

    Livewire::test(ViewRegister::class, ['record' => $register->id])
        ->assertSee('Outlet Hasil')
        ->assertSee('IN-SCOPE');

    $this->actingAs($this->sales, 'sanctum')->getJson("/api/registers/{$register->id}")
        ->assertOk()
        ->assertJsonPath('data.matched_outlet_id', $master->id)
        ->assertJsonPath('data.matched_outlet.kode_outlet', 'IN-SCOPE')
        ->assertJsonMissingPath('data.matched_outlet.alamat_outlet');

    $this->actingAs($this->ar, 'web');
    $register->forceFill(['matched_outlet_id' => $outside->id])->saveQuietly();
    Livewire::test(ViewRegister::class, ['record' => $register->id])
        ->assertDontSee('Outlet Hasil')
        ->assertDontSee('OUT-OF-SCOPE');
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/registers/{$register->id}")
        ->assertOk()
        ->assertJsonPath('data.matched_outlet_id', null)
        ->assertJsonPath('data.matched_outlet', null);
});
