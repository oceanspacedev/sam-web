<?php

use App\Enums\OperationalStatus;
use App\Imports\OutletImport;
use App\Models\Outlet;
use App\Models\OutletChangeArchive;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    $this->a = $this->orgUnit('IMP_A');
    $this->b = $this->orgUnit('IMP_B', $this->a['bu'], $this->a['div']);
    $this->row = fn (array $values): array => [
        'badan_usaha' => $this->a['bu']->name,
        'divisi' => $this->a['div']->name,
        'region' => $this->a['reg']->name,
        'cluster' => $this->a['clus']->name,
        ...$values,
    ];
});

test('an import never creates a second master for a code the divisi already holds, archived or differently cased', function () {
    $this->customer($this->a, ['kode_outlet' => 'IMP-1'])->delete();
    $importer = $this->scopedUser([$this->a], ['Import:Outlet']);

    expect(fn () => (new OutletImport('create', $importer->id))->model(($this->row)([
        'kode_outlet' => 'imp-1', 'nama_outlet' => 'Toko Baru', 'alamat_outlet' => 'Jl. Baru', 'distric' => 'D1',
    ]), 2))->toThrow(Exception::class, 'sudah dipakai');

    expect(Outlet::withTrashed()->where('divisi_id', $this->a['div']->id)->count())->toBe(1);
});

test('an import updates a master only for someone who covers every point, through the writer, without reopening it', function () {
    $outlet = $this->customer($this->a, ['kode_outlet' => 'IMP-2', 'nama_outlet' => 'TOKO LAMA', 'operational_status' => OperationalStatus::TemporarilyClosed]);
    $this->point($outlet, $this->b);
    $row = ($this->row)(['kode_outlet' => 'IMP-2', 'nama_outlet' => 'TOKO BARU']);

    $partial = $this->scopedUser([$this->a], ['Import:Outlet']);

    expect(fn () => (new OutletImport('update', $partial->id))->model($row, 2))
        ->toThrow(Exception::class, 'semua cabang');
    expect($outlet->fresh()->nama_outlet)->toBe('TOKO LAMA');

    $whole = $this->scopedUser([$this->a, $this->b], ['Import:Outlet']);
    (new OutletImport('update', $whole->id))->model($row, 2);

    $outlet->refresh();
    $archive = $outlet->changeArchives()->sole();

    expect($outlet->nama_outlet)->toBe('TOKO BARU')
        ->and($outlet->operational_status)->toBe(OperationalStatus::TemporarilyClosed)
        ->and($archive->action)->toBe(OutletChangeArchive::ACTION_UPDATE)
        ->and($archive->request_meta)->toBe(['path' => 'import'])
        ->and($archive->actor_user_id)->toBe($whole->id);
});
