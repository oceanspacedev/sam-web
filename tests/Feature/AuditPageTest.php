<?php

use App\Filament\Resources\Audits\AuditResource;
use App\Filament\Resources\Audits\Pages\ListAudits;
use App\Models\Role;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

it('lists admin activity and opens one entry', function (): void {
    Filament::setCurrentPanel('admin');
    $role = Role::factory()->create(['name' => 'SUPER ADMIN', 'can_access_web' => true, 'organizational_scope_level' => 'all']);
    $admin = User::factory()->create(['role_id' => $role->id, 'nama_lengkap' => 'ADMIN AUDIT']);
    $admin->assignRole($role);
    $this->actingAs($admin);

    activity('filament-admin')->causedBy($admin)->event('updated')->withProperties(['nama' => 'BARU'])->log('Outlet diperbarui');
    $entry = AuditResource::getEloquentQuery()->latest('id')->firstOrFail();

    // MySQL refuses an unknown column. SQLite reads it as text, so the pages alone would pass here.
    expect(array_diff(array_keys($entry->causer->getAttributes()), Schema::getColumnListing('users')))->toBe([]);

    Livewire::test(ListAudits::class)->call('loadTable')->assertCanSeeTableRecords([$entry]);

    $this->get(AuditResource::getUrl('view', ['record' => $entry]))->assertOk()->assertSee('ADMIN AUDIT');
});
