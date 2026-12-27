<?php

use App\Enums\SupportStatus;
use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportDesk;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/** Problems and questions sent from the help menu, answered by the office in SAM Web. */
beforeEach(function (): void {
    Storage::fake('public');
    Http::fake();
    Filament::setCurrentPanel('admin');
    config(['services.onesignal.api_key' => 'os_v2_app_test']);
    $this->unit = $this->orgUnit('SUP');
    $this->sales = $this->requester([$this->unit]);
    $this->sales->update(['nama_lengkap' => 'BUDI', 'id_notif' => (string) Str::uuid()]);
    $this->admin = $this->scopedUser([$this->unit], [SupportDesk::VIEW, SupportDesk::REPLY]);
    $this->elsewhere = $this->scopedUser([$this->orgUnit('SUP_X')], [SupportDesk::VIEW, SupportDesk::REPLY]);
});

function askOffice($test, array $input = [], ?User $by = null): TestResponse
{
    return $test->actingAs($by ?? $test->sales, 'sanctum')->post('/api/support-tickets', [
        'category' => 'APP_PROBLEM',
        'client_request_id' => (string) Str::uuid(),
        'body' => 'Aplikasi tertutup sendiri waktu buka kamera',
        'device' => ['app' => '2.10.0', 'os' => 'Android 14', 'model' => 'realme C55'],
        ...$input,
    ], ['Accept' => 'application/json']);
}

function writeToOffice($test, int $id, array $input = []): TestResponse
{
    return $test->actingAs($test->sales, 'sanctum')->post("/api/support-tickets/{$id}/messages", [
        'client_request_id' => (string) Str::uuid(), 'body' => 'Masih sama', ...$input,
    ], ['Accept' => 'application/json']);
}

test('a report reaches the office that covers the reporter, once', function () {
    $input = ['client_request_id' => (string) Str::uuid(), 'attachments' => [UploadedFile::fake()->image('layar.png')]];
    $id = askOffice($this, $input)->assertCreated()
        ->assertJsonPath('data.status', 'OPEN')
        ->assertJsonPath('data.category_label', 'Kendala Aplikasi')
        ->assertJsonPath('data.title', 'Aplikasi tertutup sendiri waktu buka kamera')
        ->assertJsonCount(1, 'data.messages')
        ->json('data.id');
    askOffice($this, [...$input, 'attachments' => [UploadedFile::fake()->image('layar.png')]])->assertOk()->assertJsonPath('data.id', $id);

    expect(SupportTicket::query()->sole()->device)->toBe(['Versi aplikasi' => '2.10.0', 'Sistem HP' => 'Android 14', 'Tipe HP' => 'realme C55'])
        ->and(Storage::disk('public')->allFiles('support-tickets'))->toHaveCount(1)
        ->and($this->admin->notifications()->count())->toBe(1)
        ->and($this->admin->notifications()->sole()->data['title'])->toBe('Laporan baru dari BUDI')
        ->and($this->elsewhere->notifications()->count())->toBe(0)
        ->and($this->sales->notifications()->count())->toBe(0);
});

test('an empty or unknown report is refused', function () {
    askOffice($this, ['body' => ' '])->assertUnprocessable()->assertJsonPath('errors.body.0', 'Isi laporan wajib diisi.');
    askOffice($this, ['category' => 'MANUAL_VISIT'])->assertUnprocessable()->assertJsonStructure(['errors' => ['category']]);
    askOffice($this, ['attachments' => [UploadedFile::fake()->create('virus.exe', 10)]])->assertUnprocessable();
    expect(SupportTicket::query()->count())->toBe(0);
});

test('the office answers and the reporter hears it in the bell and by push', function () {
    $id = askOffice($this)->json('data.id');

    $this->actingAs($this->admin, 'web');
    Livewire::test(ViewSupportTicket::class, ['record' => $id])
        ->assertOk()
        ->assertSee('Aplikasi tertutup sendiri waktu buka kamera')
        ->assertSee('realme C55')
        ->callAction('reply', ['body' => 'Coba perbarui aplikasi dulu ya.', 'done' => false])
        ->assertHasNoActionErrors()
        ->assertSee('Coba perbarui aplikasi dulu ya.');

    expect(SupportTicket::query()->find($id)->status)->toBe(SupportStatus::Answered);
    $this->actingAs($this->sales, 'sanctum')->getJson('/api/notifications')->assertOk()
        ->assertJsonPath('data.0.support_ticket_id', $id)
        ->assertJsonPath('data.0.outlet_request_id', null)
        ->assertJsonPath('data.0.label', 'Dibalas Admin')
        ->assertJsonPath('data.0.body', 'Coba perbarui aplikasi dulu ya.')
        ->assertJsonPath('data.0.status', 'UNREAD');
    Http::assertSent(fn (Request $push): bool => $push['data']['route'] === "/help/{$id}");
    $this->getJson("/api/support-tickets/{$id}")->assertOk()
        ->assertJsonPath('data.status_label', 'Dibalas Admin')
        ->assertJsonPath('data.messages.1.from_staff', true);
});

test('an answer stands when the push to the phone fails', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['errors' => ['boom']], 500)]);
    $id = askOffice($this)->json('data.id');

    $this->actingAs($this->admin, 'web');
    Livewire::test(ViewSupportTicket::class, ['record' => $id])->callAction('reply', ['body' => 'Sudah bisa?', 'done' => true])->assertNotified('Balasan terkirim, laporan selesai');
    expect(SupportTicket::query()->find($id)->status)->toBe(SupportStatus::Done)
        ->and($this->sales->notifications()->count())->toBe(1);
});

test('a message of the reporter opens the report again and tells the office once', function () {
    $id = askOffice($this)->json('data.id');
    app(SupportDesk::class)->reply(SupportTicket::query()->find($id), $this->admin, 'Sudah diperbaiki', true);
    expect(SupportTicket::query()->find($id))->status->toBe(SupportStatus::Done)->closed_at->not->toBeNull();

    $message = ['client_request_id' => (string) Str::uuid()];
    writeToOffice($this, $id, $message)->assertOk()->assertJsonPath('data.status', 'OPEN')->assertJsonPath('data.closed_at', null)->assertJsonCount(3, 'data.messages');
    writeToOffice($this, $id, $message)->assertOk()->assertJsonCount(3, 'data.messages');
    writeToOffice($this, $id, ['body' => 'Ini fotonya', 'attachments' => [UploadedFile::fake()->image('a.jpg')]])->assertOk()->assertJsonCount(4, 'data.messages');
    writeToOffice($this, $id, ['body' => ''])->assertUnprocessable();

    expect($this->admin->notifications()->pluck('data')->pluck('title')->countBy()->all())->toEqual(['Laporan baru dari BUDI' => 1, 'BUDI membalas' => 1]);
});

test('the reporter closes what is solved, nobody else reads or writes it', function () {
    $id = askOffice($this)->json('data.id');
    $colleague = $this->requester([$this->unit]);

    $this->actingAs($colleague, 'sanctum')->getJson("/api/support-tickets/{$id}")->assertNotFound();
    $this->postJson("/api/support-tickets/{$id}/close")->assertNotFound();
    $this->postJson("/api/support-tickets/{$id}/messages", ['client_request_id' => (string) Str::uuid(), 'body' => 'x'])->assertNotFound();
    $this->actingAs($this->sales, 'sanctum')->postJson("/api/support-tickets/{$id}/close")->assertOk()->assertJsonPath('data.status', 'DONE');
});

test('my reports mixes conversations and requests, newest first, and only mine', function () {
    $this->travelTo('2026-12-23 14:00:00');
    $outlet = $this->customer($this->unit, ['nama_outlet' => 'Toko Sinar', 'kode_outlet' => 'SNR1']);
    askOffice($this, [], $this->requester([$this->unit]))->assertCreated();
    $this->sales->update(['tm_id' => $this->requester([$this->unit])->id]);
    $ticketId = askOffice($this)->json('data.id');
    $this->travel(5)->minutes();
    $request = $this->actingAs($this->sales, 'sanctum')->postJson('/api/outlet-requests', [
        'type' => 'RESET_DETAIL', 'outlet_id' => $outlet->id, 'outlet_detail_id' => $this->primaryPoint($outlet)->id,
        'client_request_id' => (string) Str::uuid(), 'reason' => 'Toko direnovasi', 'payload' => [],
    ]);
    $rename = $this->postJson('/api/outlet-requests', [
        'type' => 'UPDATE_CUSTOMER', 'outlet_id' => $outlet->id, 'client_request_id' => (string) Str::uuid(),
        'reason' => 'Ganti nama', 'payload' => ['nama_outlet' => 'Toko Baru'],
    ]);

    $list = $this->getJson('/api/help-reports')->assertOk()->assertJsonPath('meta.pagination.total', 2);
    expect(collect($list->json('data'))->pluck('ref')->all())->toBe(['SAM-P'.$request->json('data.id'), 'SAM-L'.$ticketId])
        ->and($list->json('data.0'))->toMatchArray(['outlet_request_id' => $request->json('data.id'), 'support_ticket_id' => null, 'type_label' => 'Reset Outlet', 'title' => 'Toko Sinar (SNR1)', 'status' => 'open', 'needs_reporter' => false])
        ->and($list->json('data.1'))->toMatchArray(['support_ticket_id' => $ticketId, 'type_label' => 'Kendala Aplikasi', 'status_label' => 'Menunggu Admin']);
    $this->getJson('/api/help-reports?per_page=1&page=2')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.support_ticket_id', $ticketId);
});

test('the office sees the reports of its own area only', function () {
    $id = askOffice($this)->json('data.id');
    $ticket = SupportTicket::query()->find($id);

    $this->actingAs($this->admin, 'web');
    Livewire::test(ListSupportTickets::class)->assertCanSeeTableRecords([$ticket])->assertActionHidden('connectHelpdesk');
    $this->actingAs($this->elsewhere, 'web');
    Livewire::test(ListSupportTickets::class)->assertCanNotSeeTableRecords([$ticket]);
    $this->get("/admin/support-tickets/{$id}")->assertNotFound();
    $this->actingAs($this->sales, 'web')->get('/admin/support-tickets')->assertForbidden();

    $reader = $this->scopedUser([$this->unit], [SupportDesk::VIEW]);
    $this->actingAs($reader, 'web');
    Livewire::test(ViewSupportTicket::class, ['record' => $id])->assertActionHidden('reply');
});
