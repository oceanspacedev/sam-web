<?php

use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Models\HelpdeskToken;
use App\Models\SupportTicket;
use App\Services\Support\SupportDesk;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

/** What helpdesk reads and sends, by its integration contract v1.3. */
beforeEach(function (): void {
    Storage::fake('public');
    Http::fake();
    Filament::setCurrentPanel('admin');
    $this->travelTo('2026-12-23 14:00:00');
    $this->unit = $this->orgUnit('HD');
    $this->admin = $this->scopedUser([$this->unit], [SupportDesk::VIEW, SupportDesk::REPLY], level: 'all');
    $this->sales = $this->requester([$this->unit]);
    $this->tm = $this->requester([$this->unit]);
    $this->sales->update(['nama_lengkap' => 'BUDI', 'tm_id' => $this->tm->id]);
    $this->outlet = $this->customer($this->unit, ['nama_outlet' => 'Toko Sinar', 'kode_outlet' => 'SNR1']);
    $this->token = tokenIn(HelpdeskToken::newConnectionCode($this->admin, 'https://sam.test/api/helpdesk/v1'));
});

function tokenIn(string $code): string
{
    return json_decode(base64_decode(strtr(Str::after($code, 'hd1_'), '-_', '+/')), true)['token'];
}

function helpdesk($test, string $method, string $path, array $data = [], ?string $token = null)
{
    return $test->withToken($token ?? $test->token)->{$method}('/api/helpdesk/v1/'.$path, ...($method === 'get' ? [['Accept' => 'application/json']] : [$data, ['Accept' => 'application/json']]));
}

function ticketFromHelpdesk(array $input = []): array
{
    return array_replace_recursive([
        'idempotency_key' => 'hd-1',
        'category_key' => 'KENDALA',
        'title' => 'Tidak bisa login',
        'reporter' => ['name' => 'Sari', 'phone' => '6281200000000', 'unit' => 'Finance'],
        'answers' => ['name' => 'Sari', 'phone' => '6281200000000', 'body' => 'Muncul tulisan akun tidak aktif'],
    ], $input);
}

test('helpdesk is let in only with a valid key', function () {
    $this->getJson('/api/helpdesk/v1/categories')->assertUnauthorized();
    helpdesk($this, 'get', 'categories', token: 'salah')->assertUnauthorized();
    helpdesk($this, 'get', 'categories')->assertOk()->assertJsonPath('data.0.key', 'KENDALA')->assertJsonPath('data.0.active', true);
    expect(HelpdeskToken::query()->sole()->last_used_at)->not->toBeNull()
        ->and(HelpdeskToken::query()->sole()->token_hash)->not->toBe($this->token);
});

test('a new code leaves the previous one a day to be replaced', function () {
    $old = $this->token;
    $this->token = tokenIn(HelpdeskToken::newConnectionCode($this->admin, 'https://sam.test/api/helpdesk/v1'));

    helpdesk($this, 'get', 'categories', token: $old)->assertOk();
    $this->travel(25)->hours();
    helpdesk($this, 'get', 'categories', token: $old)->assertUnauthorized();
    helpdesk($this, 'get', 'categories')->assertOk();
});

test('every category has a form with the fields of the contract', function () {
    foreach (helpdesk($this, 'get', 'categories')->json('data') as $category) {
        $form = helpdesk($this, 'get', 'forms/'.$category['key'])->assertOk()->json('data');
        expect($form['key'])->toBe($category['key'])
            ->and(collect($form['fields'])->pluck('type', 'key')->all())->toBe(['name' => 'text', 'phone' => 'phone', 'username' => 'text', 'body' => 'textarea', 'attachments' => 'files']);
    }
    helpdesk($this, 'get', 'forms/VISIT')->assertNotFound();
});

test('a ticket sent twice is stored once and can be followed', function () {
    $first = helpdesk($this, 'post', 'tickets', ticketFromHelpdesk(['answers' => ['attachments' => [UploadedFile::fake()->image('layar.jpg')]]]))->assertCreated();
    $ref = $first->json('data.ref');
    helpdesk($this, 'post', 'tickets', ticketFromHelpdesk())->assertOk()->assertJsonPath('data.ref', $ref);
    $ticket = SupportTicket::query()->sole();

    expect($first->json('data.status'))->toBe(['code' => 'open', 'label' => 'Menunggu Admin'])
        ->and($first->json('data.files.0.url'))->toStartWith('http')
        ->and($ticket->reporter)->toMatchArray(['phone' => '6281200000000', 'unit' => 'Finance'])
        ->and($this->admin->notifications()->count())->toBe(1);

    app(SupportDesk::class)->reply($ticket, $this->admin, 'Akun sudah aktif', true);
    helpdesk($this, 'get', "tickets/{$ref}")->assertOk()
        ->assertJsonPath('data.status.code', 'done')
        ->assertJsonPath('data.comments.0.body', 'Akun sudah aktif')
        ->assertJsonPath('data.comments.0.author', 'Admin SAM')
        ->assertJsonPath('data.timeline.1.label', 'Selesai');
    helpdesk($this, 'get', 'tickets/SAM-L999999')->assertNotFound();
    helpdesk($this, 'get', 'tickets/apa-saja')->assertNotFound();
});

test('a refusal names the field the way helpdesk reads it', function () {
    helpdesk($this, 'post', 'tickets', ticketFromHelpdesk(['answers' => ['body' => '']]))->assertUnprocessable()
        ->assertExactJson(['message' => 'Isi laporan wajib diisi.', 'errors' => ['answers.body' => ['Isi laporan wajib diisi.']]]);
    helpdesk($this, 'post', 'tickets', ticketFromHelpdesk(['category_key' => 'VISIT']))->assertUnprocessable()->assertJsonPath('message', 'Kategori tidak dikenal.');
    helpdesk($this, 'get', 'tickets?status=ngawur')->assertUnprocessable();
});

test('the list shows reports from the app too, filtered and counted', function () {
    $fromHelpdesk = helpdesk($this, 'post', 'tickets', ticketFromHelpdesk())->json('data.ref');
    $this->travel(1)->minutes();
    $request = $this->actingAs($this->sales, 'sanctum')->post('/api/outlet-requests', [
        'type' => 'MANUAL_VISIT', 'outlet_id' => $this->outlet->id, 'outlet_detail_id' => $this->primaryPoint($this->outlet)->id,
        'client_request_id' => (string) Str::uuid(), 'reason' => 'HP mati',
        'payload' => json_encode(['visit_date' => '2026-12-22', 'check_in_time' => '09:15', 'check_out_time' => '09:55', 'laporan_visit' => 'Cek display', 'transaksi' => 'NO']),
        'evidence' => [UploadedFile::fake()->image('toko.jpg')],
    ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
    $this->app['auth']->forgetGuards();

    $all = helpdesk($this, 'get', 'tickets')->assertOk();
    expect(collect($all->json('data'))->pluck('ref')->all())->toBe(["SAM-P{$request}", $fromHelpdesk])
        ->and($all->json('data.0.category'))->toBe(['key' => 'VISIT', 'name' => 'Visit Manual'])
        ->and($all->json('data.0.reporter.name'))->toBe('BUDI')
        ->and($all->json('data.0.status.label'))->toStartWith('Menunggu')
        ->and($all->json('data.0.url'))->toContain("/admin/outlet-requests/{$request}")
        ->and($all->json('data.1.source'))->toBe('helpdesk')
        ->and($all->json('meta.counts'))->toBe(['open' => 2, 'in_progress' => 0, 'done' => 0, 'cancelled' => 0]);

    $this->actingAs($this->tm, 'sanctum')->postJson("/api/outlet-requests/{$request}/decision", ['action' => 'REJECT', 'reason' => 'Tidak ada kunjungan'])->assertOk();
    $this->app['auth']->forgetGuards();
    helpdesk($this, 'get', 'tickets?status=cancelled')->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('meta.counts.open', 1)->assertJsonPath('meta.counts.cancelled', 1);

    foreach (['sinar' => "SAM-P{$request}", 'budi' => "SAM-P{$request}", "SAM-P{$request}" => "SAM-P{$request}", 'login' => $fromHelpdesk] as $words => $ref) {
        expect(collect(helpdesk($this, 'get', 'tickets?q='.urlencode($words))->json('data'))->pluck('ref')->all())->toBe([$ref]);
    }
    helpdesk($this, 'get', 'tickets?q=100%25')->assertOk()->assertJsonCount(0, 'data');
    helpdesk($this, 'get', "tickets?refs[]={$fromHelpdesk}&refs[]=LAIN-1")->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ref', $fromHelpdesk);
    helpdesk($this, 'get', 'tickets?refs[]=LAIN-1')->assertOk()->assertJsonCount(0, 'data');

    $snapshot = helpdesk($this, 'get', "tickets/SAM-P{$request}")->assertOk()->json('data');
    expect(collect($snapshot['summary'])->pluck('value', 'label'))
        ->get('Toko')->toBe('Toko Sinar (SNR1)')
        ->get('Alasan')->toBe('HP mati')
        ->and(collect($snapshot['timeline'])->pluck('label')->all())->toBe(['Laporan dikirim', 'Ditolak'])
        ->and($snapshot['files'])->toHaveCount(1);
});

test('an admin with full access makes the connection code and can cut it', function () {
    $this->actingAs($this->admin, 'web');
    $page = Livewire::test(ListSupportTickets::class)->callAction('connectHelpdesk')->assertActionMounted('showHelpdeskCode')->assertMountedActionModalSee('hd1_');
    preg_match('/hd1_[\w-]+/', $page->instance()->getMountedAction()->getModalContent()->render(), $code);
    $sent = json_decode(base64_decode(strtr(Str::after($code[0], 'hd1_'), '-_', '+/')), true);
    expect($sent)->toMatchArray(['v' => 1, 'name' => 'SAM', 'url' => url('/api/helpdesk/v1')]);
    $this->app['auth']->forgetGuards();
    helpdesk($this, 'get', 'categories', token: $sent['token'])->assertOk();

    $this->actingAs($this->admin, 'web');
    Livewire::test(ListSupportTickets::class)->callAction('disconnectHelpdesk');
    helpdesk($this, 'get', 'categories', token: $sent['token'])->assertUnauthorized();
    helpdesk($this, 'get', 'categories')->assertUnauthorized();
});
