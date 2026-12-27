<?php

use App\Enums\OutletRequestType;
use App\Filament\Resources\OutletRequests\OutletRequestComparison;
use App\Filament\Resources\OutletRequests\Pages\ListOutletRequests;
use App\Filament\Resources\OutletRequests\Pages\ViewOutletRequest;
use App\Filament\Resources\Visits\Pages\ListVisits;
use App\Models\OutletRequest;
use App\Models\Permission;
use App\Models\PlanVisit;
use App\Models\User;
use App\Models\Visit;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/** Reports from the help menu: a visit that could not be recorded, and an outlet to be reset. */
beforeEach(function (): void {
    Storage::fake('public');
    Filament::setCurrentPanel('admin');
    $this->travelTo('2026-12-23 14:00:00'); // Wednesday
    $this->unit = $this->orgUnit('HELP');
    $this->outlet = $this->customer($this->unit, ['nama_outlet' => 'Toko Sinar', 'kode_outlet' => 'SNR1', 'nama_pemilik_outlet' => 'PEMILIK', 'nomer_tlp_outlet' => '0800', 'poto_ktp' => 'outlets/ktp.jpg']);
    $this->point = $this->primaryPoint($this->outlet);
    $this->tm = $this->requester([$this->orgUnit('HELP_X')]);
    $this->sales = $this->requester([$this->unit]);
    $this->sales->update(['tm_id' => $this->tm->id]);
    $this->admin = $this->scopedUser([$this->unit], ['Reset:Outlet']);
});

function reportVisit($test, array $payload = [], array $input = [], ?User $by = null)
{
    return $test->actingAs($by ?? $test->sales, 'sanctum')->post('/api/outlet-requests', [
        'type' => 'MANUAL_VISIT',
        'outlet_id' => $test->outlet->id,
        'outlet_detail_id' => $test->point->id,
        'client_request_id' => (string) Str::uuid(),
        'reason' => 'HP mati saat di toko',
        'payload' => json_encode([
            'visit_date' => '2026-12-22', 'check_in_time' => '09:15', 'check_out_time' => '09:55',
            'laporan_visit' => 'Cek display', 'transaksi' => 'YES', ...$payload,
        ]),
        'evidence' => [UploadedFile::fake()->image('depan.jpg'), UploadedFile::fake()->image('dalam.jpg')],
        ...$input,
    ], ['Accept' => 'application/json']);
}

function reportReset($test, array $payload = [], array $input = [])
{
    return $test->actingAs($test->sales, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'RESET_DETAIL',
        'outlet_id' => $test->outlet->id,
        'outlet_detail_id' => $test->point->id,
        'client_request_id' => (string) Str::uuid(),
        'reason' => 'Foto toko lama, sudah renovasi',
        'payload' => $payload,
        ...$input,
    ]);
}

function decideReport($test, User $user, int $id, string $action = 'APPROVE', ?string $reason = null)
{
    return $test->actingAs($user, 'sanctum')->postJson("/api/outlet-requests/{$id}/decision", ['action' => $action, 'reason' => $reason]);
}

test('the times count in the zone of the phone they were read off', function () {
    // 14.55 in Makassar is 13.55 for SAM, where it is 14.00 now.
    $today = ['visit_date' => '2026-12-23', 'check_in_time' => '14:10', 'check_out_time' => '14:55'];
    reportVisit($this, $today)->assertStatus(422)->assertJsonValidationErrors('check_out_time');
    $id = reportVisit($this, [...$today, 'utc_offset' => 480])->assertCreated()->json('data.id');

    $shown = collect(OutletRequestComparison::rows(OutletRequest::query()->findOrFail($id)))->pluck('after', 'field');
    expect($shown['Jam datang'])->toBe('14:10 WITA')
        ->and($shown['Jam pulang'])->toBe('14:55 WITA')
        ->and($shown->keys()->all())->toBe(['Tanggal kunjungan', 'Jam datang', 'Jam pulang', 'Transaksi', 'Laporan']);

    decideReport($this, $this->tm, $id)->assertOk();
    $visit = Visit::query()->sole();
    expect($visit->check_in_time->format('Y-m-d H:i'))->toBe('2026-12-23 13:10')
        ->and($visit->check_out_time->format('Y-m-d H:i'))->toBe('2026-12-23 13:55')
        ->and($visit->durasi_visit)->toBe(45);
});

test('a visit that could not be recorded counts once the superior approves it', function () {
    $id = reportVisit($this)->assertCreated()
        ->assertJsonPath('data.type_label', 'Visit Manual')
        ->assertJsonPath('data.current_step_label', "Menunggu {$this->tm->nama_lengkap} (atasan)")
        ->json('data.id');
    expect(Visit::query()->count())->toBe(0);
    $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->tm->id]);

    // Changes at the outlet meanwhile do not make the report out of date.
    $this->outlet->update(['nama_outlet' => 'Toko Sinar Baru']);
    $visitId = decideReport($this, $this->tm, $id)->assertOk()->assertJsonPath('data.status', 'APPROVED')->json('data.result.visit_id');

    $visit = Visit::query()->sole();
    expect($visit->id)->toBe($visitId)
        ->and($visit->user_id)->toBe($this->sales->id)
        ->and($visit->tanggal_visit->toDateString())->toBe('2026-12-22')
        ->and($visit->check_in_time->format('Y-m-d H:i'))->toBe('2026-12-22 09:15')
        ->and($visit->check_out_time->format('Y-m-d H:i'))->toBe('2026-12-22 09:55')
        ->and($visit->durasi_visit)->toBe(40)
        ->and($visit->tipe_visit)->toBe('EXTRACALL')
        ->and($visit->transaksi)->toBe('YES')
        ->and($visit->laporan_visit)->toBe('Cek display')
        ->and($visit->outlet_detail_snapshot['id'])->toBe($this->point->id)
        ->and($visit->latlong_in)->toBeNull();

    // The visit owns copies: the evidence stays with the request.
    $evidence = OutletRequest::query()->findOrFail($id)->evidence;
    Storage::disk('public')->assertExists([...$evidence, $visit->picture_visit_in, $visit->picture_visit_out]);
    expect($evidence)->not->toContain($visit->picture_visit_in);

    $this->actingAs($this->sales, 'sanctum')->getJson('/api/visit?date=2026-12-22&period=day')->assertOk()
        ->assertJsonPath('data.0.approval_note', 'Dicatat lewat Visit Manual');
    $this->actingAs($this->sales, 'sanctum')->getJson("/api/visit/{$visit->id}")->assertOk()
        ->assertJsonPath('data.approval_note', 'Dicatat lewat Visit Manual');
});

test('it realizes the plan of that week, like a check-in', function () {
    $plan = PlanVisit::factory()->create([
        'user_id' => $this->sales->id, 'visitable_type' => $this->outlet::class, 'visitable_id' => $this->outlet->id,
        'schedule_scope' => 'weekly', 'period_start' => '2026-12-21', 'period_end' => '2026-12-27',
    ]);

    decideReport($this, $this->tm, reportVisit($this)->json('data.id'))->assertOk();

    expect(Visit::query()->sole()->tipe_visit)->toBe('PLANNED')
        ->and($plan->fresh()->realized_visit_id)->toBe(Visit::query()->sole()->id);
});

test('it completes a visit whose check-out is missing instead of adding one', function () {
    $visit = Visit::factory()->create([
        'user_id' => $this->sales->id, 'visitable_type' => $this->outlet::class, 'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-12-22', 'check_in_time' => '2026-12-22 09:05:00', 'check_out_time' => null, 'picture_visit_in' => 'visit-in/asli.jpg', 'latlong_in' => '-6.2,106.8',
    ]);

    reportVisit($this, ['check_in_time' => '08:00', 'check_out_time' => '09:00'])->assertStatus(422)->assertJsonPath('errors.check_out_time.0', 'Check-in sudah tercatat jam 09.05. Jam pulang harus setelahnya.');
    reportVisit($this, ['check_in_time' => '09:00', 'check_out_time' => '10:00', 'utc_offset' => 480])->assertStatus(422)->assertJsonPath('errors.check_out_time.0', 'Check-in sudah tercatat jam 10.05. Jam pulang harus setelahnya.');
    decideReport($this, $this->tm, reportVisit($this)->assertCreated()->json('data.id'))->assertOk()->assertJsonPath('data.result.visit_id', $visit->id);

    $visit->refresh();
    expect(Visit::query()->count())->toBe(1)
        ->and($visit->check_in_time->format('H:i'))->toBe('09:05')
        ->and($visit->check_out_time->format('H:i'))->toBe('09:55')
        ->and($visit->picture_visit_in)->toBe('visit-in/asli.jpg')
        ->and($visit->picture_visit_out)->not->toBeNull()
        ->and($visit->approvalNote())->toBe('Dicatat lewat Visit Manual');
});

test('an outlet keeps to one visit a day per sales', function () {
    $first = reportVisit($this)->assertCreated()->json('data.id');
    reportVisit($this, ['check_in_time' => '13:00', 'check_out_time' => '13:30'])->assertStatus(409)->assertJsonPath('data.outlet_request_id', $first);
    $other = $this->requester([$this->unit]);
    $other->update(['tm_id' => $this->tm->id]);
    reportVisit($this, by: $other)->assertCreated();

    Visit::factory()->create([
        'user_id' => $this->sales->id, 'visitable_type' => $this->outlet::class, 'visitable_id' => $this->outlet->id,
        'tanggal_visit' => '2026-12-22', 'check_in_time' => '2026-12-22 10:00:00', 'check_out_time' => '2026-12-22 10:30:00',
    ]);
    decideReport($this, $this->tm, $first)->assertStatus(422)->assertJsonPath('data.reason', 'already_visited');
    decideReport($this, $this->tm, $first, 'REJECT', 'Sudah tercatat')->assertOk();
    reportVisit($this)->assertStatus(422)->assertJsonPath('data.reason', 'already_visited');
});

test('it needs a reason, a photo, and a day of the last week that is over', function (array $payload, array $input, string $field) {
    reportVisit($this, $payload, $input)->assertStatus(422)->assertJsonValidationErrorFor($field);
    expect(OutletRequest::query()->count())->toBe(0);
})->with([
    'no reason' => [[], ['reason' => ''], 'reason'],
    'no photo' => [[], ['evidence' => []], 'evidence'],
    'only a pdf' => [[], fn (): array => ['evidence' => [UploadedFile::fake()->createWithContent('surat.pdf', "%PDF-1.4\n%%EOF")]], 'evidence'],
    'eight days ago' => [['visit_date' => '2026-12-15'], [], 'visit_date'],
    'later today' => [['visit_date' => '2026-12-23', 'check_in_time' => '13:00', 'check_out_time' => '15:00'], [], 'check_out_time'],
    'left before arriving' => [['check_out_time' => '09:00'], [], 'check_out_time'],
    'no transaction status' => [['transaksi' => null], [], 'transaksi'],
]);

test('a phone whose clock runs ahead a little is not refused', function () {
    reportVisit($this, ['visit_date' => '2026-12-23', 'check_in_time' => '13:00', 'check_out_time' => '14:04'])->assertCreated();
});

test('whoever enters visits in SAM Web may settle the report at once, but only the superior is told', function () {
    $clerk = $this->approver([$this->unit]);
    $clerk->role->givePermissionTo(Permission::firstOrCreate(['name' => 'Create:Visit', 'guard_name' => 'web']));
    $ar = $this->approver([$this->unit]);
    $id = reportVisit($this)->assertCreated()->json('data.id');
    $reset = reportReset($this)->assertCreated()->json('data.id');

    $this->assertDatabaseHas('notifications', ['notifiable_id' => $this->tm->id]);
    $this->assertDatabaseMissing('notifications', ['notifiable_id' => $clerk->id]);
    decideReport($this, $ar, $id)->assertForbidden();
    decideReport($this, $clerk->fresh(), $reset)->assertForbidden();
    decideReport($this, $clerk->fresh(), $id)->assertOk()->assertJsonPath('data.status', 'APPROVED');

    expect(Visit::query()->sole()->user_id)->toBe($this->sales->id);
});

test('a phone can keep the outlets of its sales for when SAM cannot be reached', function () {
    $branch = $this->point($this->outlet, $this->unit, ['name' => 'Cabang Barat', 'alamat_outlet' => 'Jl. Barat 1']);
    $this->customer($this->unit, ['nama_outlet' => 'Toko Tutup', 'operational_status' => 'CLOSED']);
    $this->customer($this->orgUnit('ELSEWHERE'), ['nama_outlet' => 'Toko Lain']);

    $kept = $this->actingAs($this->sales, 'sanctum')->getJson('/api/visit/manual-outlets')->assertOk()->json('data');

    expect($kept)->toHaveCount(1)
        ->and($kept[0])->toMatchArray(['id' => $this->outlet->id, 'kode_outlet' => 'SNR1', 'nama_outlet' => 'Toko Sinar'])
        ->and(array_column($kept[0]['details'], 'id'))->toBe([$this->point->id, $branch->id])
        ->and($kept[0]['details'][1])->toBe(['id' => $branch->id, 'name' => 'Cabang Barat', 'alamat_outlet' => 'Jl. Barat 1']);
});

test('a returned report can still be corrected when the week has passed', function () {
    $id = reportVisit($this, ['visit_date' => '2026-12-16'])->assertCreated()->json('data.id');
    decideReport($this, $this->tm, $id, 'REVISE', 'Jam pulang salah')->assertOk();
    $this->travel(3)->days();

    $this->actingAs($this->sales, 'sanctum')->postJson("/api/outlet-requests/{$id}/resubmit", ['payload' => ['check_out_time' => '10:20']])->assertOk();
    decideReport($this, $this->tm, $id)->assertOk();

    expect(Visit::query()->sole()->check_out_time->format('Y-m-d H:i'))->toBe('2026-12-16 10:20');
});

test('the admin resets the outlet by approving, and the sales can fill it in again', function () {
    $id = reportReset($this)->assertCreated()->assertJsonPath('data.current_step_label', 'Menunggu Admin')->json('data.id');
    decideReport($this, $this->tm, $id)->assertNotFound();
    $this->actingAs($this->admin, 'sanctum')->getJson('/api/outlet-requests?scope=inbox')->assertJsonPath('data.0.id', $id);

    decideReport($this, $this->admin, $id)->assertOk()->assertJsonPath('data.status', 'APPROVED');

    $this->outlet->refresh();
    expect($this->point->fresh()->latlong)->toBeNull()
        ->and($this->outlet->nama_pemilik_outlet)->toBe('PEMILIK')
        ->and($this->outlet->reset_count_yearly)->toBe(1)
        ->and($this->outlet->changeArchives()->latest('id')->first()->old_values['latlong'])->not->toBeNull();

    $again = $this->actingAs($this->sales, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'UPDATE_DETAIL', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->point->id, 'client_request_id' => (string) Str::uuid(),
        'payload' => ['alamat_outlet' => 'Jl. Baru', 'latlong' => '-6.21,106.81'],
    ]);
    $again->assertCreated()->assertJsonPath('data.status', 'APPROVED');
    expect($this->point->fresh()->latlong)->toBe('-6.21,106.81');
});

test('the reset clears the owner only when asked, and keeps to its limits', function () {
    decideReport($this, $this->admin, reportReset($this, ['with_owner' => true])->json('data.id'))->assertOk();
    expect($this->outlet->fresh()->nama_pemilik_outlet)->toBeNull();

    reportReset($this)->assertStatus(400)->assertJsonPath('data.reset_count_yearly', 1);
    $this->travel(31)->days();
    reportReset($this)->assertCreated();
    reportReset($this)->assertStatus(409);
    reportReset($this, input: ['reason' => null])->assertStatus(422);
});

test('the screen of an outlet does not offer the reports, so older apps never see them', function () {
    $types = $this->actingAs($this->sales, 'sanctum')->getJson("/api/outlet/{$this->outlet->id}")->assertOk()->json('data.allowed_request_types');

    expect($types)->toContain('UPDATE_DETAIL')->not->toContain('MANUAL_VISIT', 'RESET_DETAIL')
        ->and(OutletRequestType::options())->toHaveKeys(['MANUAL_VISIT', 'RESET_DETAIL']);
});

test('SAM Web shows what is reported and marks the visit', function () {
    $reviewer = $this->approver([$this->unit]);
    $reviewer->role->givePermissionTo(Permission::firstOrCreate(['name' => 'ViewAny:Visit', 'guard_name' => 'web']));
    $visitReport = reportVisit($this)->json('data.id');
    $reset = reportReset($this)->json('data.id');

    $this->actingAs($reviewer->fresh(), 'web');
    Livewire::test(ViewOutletRequest::class, ['record' => $visitReport])->assertOk()
        ->assertSee('Kunjungan yang dilaporkan')->assertSee('Selasa, 22 Desember 2026')->assertSee('09:15')->assertSee('Bukti 1');
    Livewire::test(ViewOutletRequest::class, ['record' => $reset])->assertOk()->assertSee('Data yang dikosongkan');
    $this->actingAs($this->admin, 'web');
    Livewire::test(ListOutletRequests::class)->assertCanSeeTableRecords(OutletRequest::query()->whereKey($reset)->get())->assertCanNotSeeTableRecords(OutletRequest::query()->whereKey($visitReport)->get());

    decideReport($this, $this->tm, $visitReport)->assertOk();
    $this->actingAs($reviewer->fresh(), 'web');
    Livewire::test(ViewOutletRequest::class, ['record' => $visitReport])->assertSee('Buka visit #')->assertSee('Disetujui dan diterapkan')->assertDontSee('SUBMITTED');
    Livewire::test(ListVisits::class)->loadTable()
        ->filterTable('manual_request_id', true)->assertCanSeeTableRecords(Visit::all())->assertSee('Dicatat lewat Visit Manual')
        ->filterTable('manual_request_id', false)->assertCanNotSeeTableRecords(Visit::all());
});
