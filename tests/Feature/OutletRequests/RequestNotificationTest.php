<?php

use App\Filament\Livewire\DatabaseNotifications;
use App\Filament\Pages\Auth\EditProfile;
use App\Models\ApprovalRequestStep;
use App\Models\OutletRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\OutletRequests\OutletRequestEngine;
use App\Services\OutletRequests\OutletRequestNotifier;
use App\Services\WhatsAppGateway;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Livewire\Livewire;
use Tests\Concerns\BuildsOutletLifecycle;

uses(BuildsOutletLifecycle::class);

beforeEach(function (): void {
    $this->unit = $this->orgUnit('BELL');
    $this->outlet = $this->customer($this->unit, ['nama_outlet' => 'Toko Lonceng', 'kode_outlet' => 'BL001', 'nama_pemilik_outlet' => 'PEMILIK', 'nomer_tlp_outlet' => '0800', 'poto_ktp' => 'outlets/ktp.jpg']);
    $this->rgm = reachable($this->requester([$this->unit]), '628111111101');
    $this->asm = reachable($this->requester([$this->unit]), '628111111102');
    $this->sales = reachable($this->requester([$this->unit]), '628111111103');
    $this->ar = reachable($this->scopedUser([$this->unit], ['ViewAny:Outlet', 'View:Outlet', 'Approve:OutletRequest', 'Confirm:Register', 'Approve:Register']), '628111111104');
    $this->asm->update(['tm_id' => $this->rgm->id]);
    $this->sales->update(['tm_id' => $this->asm->id, 'nama_lengkap' => 'BUDI']);
    $this->whatsApp = [];
    $history = &$this->whatsApp;
    app()->bind(WhatsAppGateway::class, function () use (&$history): WhatsAppGateway {
        $stack = HandlerStack::create(fn () => Create::promiseFor(new Response(201)));
        $stack->push(Middleware::history($history));

        return new WhatsAppGateway(new Client(['handler' => $stack]));
    });
    config(['services.whatsapp_gateway.token' => 'wag-secret']);
});

function reachable(User $user, string $number): User
{
    $user->update(['id_notif' => (string) Str::uuid(), 'whatsapp_number' => $number, 'whatsapp_verified_at' => now()]);

    return $user;
}

function submitRename($test, string $name = 'Toko Baru'): OutletRequest
{
    return app(OutletRequestEngine::class)->submit($test->sales, [
        'type' => 'UPDATE_PROFILE', 'outlet_id' => $test->outlet->id,
        'client_request_id' => (string) Str::uuid(), 'payload' => ['nama_outlet' => $name],
    ]);
}

function decideOn(OutletRequest $request, User $by, string $action, array $more = []): void
{
    app(OutletRequestEngine::class)->decide($request->fresh(), $by, ['action' => $action, ...$more]);
}

function bell($test, User $user, string $query = ''): TestResponse
{
    return $test->actingAs($user->fresh(), 'sanctum')->getJson('/api/notifications'.$query)->assertOk();
}

/** @return array{int, int} unread notifications, and those still waiting for work */
function counts($test, User $user): array
{
    $summary = $test->actingAs($user->fresh(), 'sanctum')->getJson('/api/notifications/summary')->assertOk()->json('data');

    return [$summary['unread_count'], $summary['task_count']];
}

/** @return list<string> phone numbers messaged since the last call, and forgets them */
function messaged($test): array
{
    $numbers = array_map(fn (array $sent): string => json_decode((string) $sent['request']->getBody(), true)['recipient']['value'], $test->whatsApp);
    array_splice($test->whatsApp, 0);

    return $numbers;
}

test('the superior is asked in the app, by push and by WhatsApp, and nobody else is', function () {
    $request = submitRename($this);

    bell($this, $this->asm)
        ->assertJsonPath('data.0.label', 'Perlu persetujuan')
        ->assertJsonPath('data.0.title', 'Toko Baru (BL001)')
        ->assertJsonPath('data.0.body', 'Ganti Nama / Pemilik, diajukan BUDI')
        ->assertJsonPath('data.0.outlet_request_id', $request->id)
        ->assertJsonPath('data.0.status', 'TODO');
    foreach ([$this->rgm, $this->ar, $this->sales] as $other) {
        bell($this, $other)->assertJsonCount(0, 'data');
    }
    expect(counts($this, $this->asm))->toBe([1, 1])->and(counts($this, $this->rgm))->toBe([0, 0]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $push): bool => $push['include_player_ids'] === [$this->asm->id_notif]
        && $push['headings']['en'] === 'Perlu persetujuan: Ganti Nama / Pemilik'
        && $push['data'] === ['route' => '/outlet-requests/'.$request->id, 'user_id' => $this->asm->id]);
    $message = json_decode((string) $this->whatsApp[0]['request']->getBody(), true);
    expect($message['message']['text'])->toStartWith("*Perlu persetujuan: Ganti Nama / Pemilik*\nToko Baru (BL001), diajukan BUDI")
        ->and(messaged($this))->toBe(['628111111102']);
});

test('WhatsApp is a personal choice: turning it off keeps the bell and the push', function () {
    $this->actingAs($this->asm, 'sanctum')->putJson('/api/user/notification-settings', ['whatsapp' => false])
        ->assertOk()->assertJsonPath('data.whatsapp_notifications', false);
    submitRename($this);

    expect(messaged($this))->toBe([]);
    Http::assertSentCount(1);
    expect(counts($this, $this->asm)[0])->toBe(1);

    $this->actingAs($this->asm->fresh(), 'sanctum')->putJson('/api/user/notification-settings', ['whatsapp' => true])
        ->assertJsonPath('data.whatsapp_notifications', true);
    submitRename($this, 'Toko Lain');
    expect(messaged($this))->toBe(['628111111102']);
});

test('WhatsApp goes to verified numbers only', function () {
    $this->asm->update(['whatsapp_verified_at' => null]);
    submitRename($this);

    expect(messaged($this))->toBe([])->and(counts($this, $this->asm)[0])->toBe(1);
    Http::assertSentCount(1);
});

test('a super admin who is the superior is asked like any other', function () {
    $admin = reachable($this->scopedUser([$this->unit], [], Role::firstOrCreate(
        ['name' => config('filament-shield.super_admin.name')],
        ['guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'all'],
    )), '628111111106');
    $this->sales->update(['tm_id' => $admin->id]);
    submitRename($this);

    expect(messaged($this))->toBe(['628111111106'])->and(counts($this, $admin))->toBe([1, 1]);
});

test('the same choice is in the SAM Web profile', function () {
    $this->actingAs($this->asm);

    Livewire::test(EditProfile::class)->assertFormSet(['whatsapp_notifications' => true])
        ->fillForm(['whatsapp_notifications' => false])->call('save')->assertHasNoFormErrors();

    expect($this->asm->fresh()->wantsWhatsApp())->toBeFalse();
});

test('SAM Web offers the WhatsApp choice only to who has a verified number', function (array $number) {
    $this->asm->update($number);
    $this->actingAs($this->asm);

    Livewire::test(EditProfile::class)->assertFormFieldDoesNotExist('whatsapp_notifications')
        ->fillForm(['nama_lengkap' => 'Nama Baru'])->call('save')->assertHasNoFormErrors();

    expect($this->asm->fresh())->nama_lengkap->toBe('Nama Baru')->whatsapp_notifications->toBeTrue();
})->with([
    'no number' => [['whatsapp_number' => null, 'whatsapp_verified_at' => null]],
    'not verified' => [['whatsapp_verified_at' => null]],
]);

test('a request that waits for a decision stays unread until it is decided, however often it is opened', function () {
    $request = submitRename($this);
    $id = bell($this, $this->asm)->json('data.0.id');

    $this->postJson("/api/notifications/{$id}/read")->assertOk()->assertJsonPath('data.unread_count', 1);
    $this->postJson('/api/notifications/read-all')->assertOk()->assertJsonPath('data.unread_count', 1);
    bell($this, $this->asm, '?filter=task')->assertJsonCount(1, 'data');

    decideOn($request, $this->asm, 'APPROVE');
    bell($this, $this->asm)->assertJsonPath('data.0.status', 'DONE');
    expect(counts($this, $this->asm))->toBe([0, 0]);
    bell($this, $this->asm, '?filter=task')->assertJsonCount(0, 'data');
});

test('the requester hears the outcome; only what needs work goes to WhatsApp', function () {
    $request = submitRename($this);
    messaged($this);

    decideOn($request, $this->asm, 'REVISE', ['reason' => 'Nama salah']);
    bell($this, $this->sales)
        ->assertJsonPath('data.0.label', 'Perlu diperbaiki')
        ->assertJsonPath('data.0.title', 'Toko Baru (BL001)')
        ->assertJsonPath('data.0.body', 'Ganti Nama / Pemilik. Alasan: Nama salah')
        ->assertJsonPath('data.0.status', 'TODO');
    expect(counts($this, $this->asm)[0])->toBe(0);
    expect(messaged($this))->toBe(['628111111103']);

    app(OutletRequestEngine::class)->resubmit($request->fresh(), $this->sales, ['payload' => ['nama_outlet' => 'Toko Betul']]);
    expect(counts($this, $this->sales)[0])->toBe(0);
    expect(counts($this, $this->asm)[0])->toBe(1);
    expect(messaged($this))->toBe(['628111111102']);

    $this->travel(1)->minutes();
    decideOn($request, $this->asm, 'APPROVE');
    $news = bell($this, $this->sales)
        ->assertJsonPath('data.0.label', 'Disetujui')
        ->assertJsonPath('data.0.status', 'UNREAD');
    expect(messaged($this))->toBe([])->and(counts($this, $this->sales))->toBe([1, 0]);
    $this->postJson('/api/notifications/'.$news->json('data.0.id').'/read')->assertJsonPath('data.unread_count', 0);
    bell($this, $this->sales)->assertJsonPath('data.0.status', 'READ');

    $rejected = submitRename($this, 'Toko Aneh');
    messaged($this);
    decideOn($rejected, $this->asm, 'REJECT', ['reason' => 'Bukan toko ini']);
    expect(messaged($this))->toBe(['628111111103']);
});

test('a cancelled request leaves nobody with work', function () {
    decideOn(submitRename($this), $this->sales, 'CANCEL');

    expect(counts($this, $this->asm)[0])->toBe(0);
    bell($this, $this->sales)->assertJsonCount(0, 'data');
});

test('a NOO asks AR at each step, without a second message to the one who just confirmed it', function () {
    $second = reachable($this->scopedUser([$this->unit], [], $this->ar->role), '628111111105');
    $admin = reachable($this->scopedUser([$this->unit], [], Role::firstOrCreate(
        ['name' => config('filament-shield.super_admin.name')],
        ['guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'all'],
    )), '628111111106');
    $register = $this->pendingNoo($this->unit, $this->sales, ['nama_outlet' => 'Toko NOO']);
    $request = OutletRequest::query()->where('register_id', $register->id)->sole();

    bell($this, $this->ar)->assertJsonPath('data.0.title', 'Toko NOO')->assertJsonPath('data.0.body', 'NOO, diajukan BUDI');
    bell($this, $this->asm)->assertJsonCount(0, 'data');
    bell($this, $admin)->assertJsonCount(0, 'data');
    expect(messaged($this))->toEqualCanonicalizing(['628111111104', '628111111105']);
    $pushed = fn (User $user): int => Http::recorded(fn (Request $push): bool => $push['include_player_ids'] === [$user->id_notif])->count();
    expect([$pushed($this->ar), $pushed($second)])->toBe([1, 1]);

    app(OutletRequestEngine::class)->setCommercialTerms($request, $this->ar, 'NOO77', 1000000, approveIfNotFinal: true);
    expect(messaged($this))->toBe(['628111111105'])->and([$pushed($this->ar), $pushed($second)])->toBe([1, 2]);
    bell($this, $this->ar)->assertJsonCount(2, 'data');
    expect(counts($this, $this->ar))->toBe([1, 1]);

    decideOn($request, $second, 'APPROVE');
    expect(counts($this, $this->ar)[0])->toBe(0);
    bell($this, $this->sales)->assertJsonPath('data.0.label', 'Disetujui')->assertJsonPath('data.0.title', 'Toko NOO (NOO77)');
});

test('adopting old NOOs does not flood AR', function () {
    $register = $this->pendingNoo($this->unit, $this->sales);
    OutletRequest::query()->where('register_id', $register->id)->delete();
    DB::table('notifications')->delete();

    $this->artisan('outlet-requests:adopt-legacy-noos')->assertSuccessful();

    expect($register->outletRequests()->count())->toBe(1);
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 0')->assertSuccessful();
    bell($this, $this->ar)->assertJsonCount(0, 'data');

    app(OutletRequestEngine::class)->setCommercialTerms($register->outletRequests()->sole(), $this->ar, 'NOO79', 1000000, approveIfNotFinal: true);
    expect(counts($this, $this->ar))->toBe([1, 1]);
    DB::table('notifications')->delete();
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 1')->assertSuccessful();
});

test('an old NOO whose creator is gone is adopted in the name of its superior', function () {
    $register = $this->pendingNoo($this->unit, $this->sales, ['tm_id' => $this->asm->id]);
    OutletRequest::query()->where('register_id', $register->id)->delete();
    $register->forceFill(['created_by_id' => null])->save();

    $this->artisan('outlet-requests:adopt-legacy-noos')->assertSuccessful();

    expect($register->outletRequests()->sole()->requested_by_id)->toBe($this->asm->id);
});

test('nobody is reminded: after two days the next superior finds it in the bell, without a message', function () {
    submitRename($this);
    expect(messaged($this))->toBe(['628111111102']);
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 0')->assertSuccessful();

    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 1')->assertSuccessful();
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 0')->assertSuccessful();

    bell($this, $this->rgm)->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.label', 'Belum diputuskan');
    bell($this, $this->asm)->assertJsonCount(1, 'data');

    foreach (range(1, 7) as $day) {
        $this->travel(1)->days();
        $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();
    }
    expect(counts($this, $this->ar))->toBe([1, 1])->and(messaged($this))->toBe([]);
    Http::assertSentCount(1);
});

test('a new superior gets the message, also when the request has waited for days', function () {
    submitRename($this);
    messaged($this);
    $this->travel(ApprovalRequestStep::ESCALATION_DAYS + 1)->days();
    $new = reachable($this->requester([$this->unit]), '628111111107');
    $this->sales->update(['tm_id' => $new->id]);
    $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();

    bell($this, $new)->assertJsonPath('data.0.label', 'Perlu persetujuan');
    expect(messaged($this))->toBe(['628111111107']);
});

test('who returned a request hears it is back when its requester left, once', function () {
    $request = submitRename($this);
    decideOn($request, $this->asm, 'REVISE', ['reason' => 'Salah ketik']);
    $register = $this->pendingNoo($this->unit, $this->sales, ['nama_outlet' => 'Toko NOO']);
    decideOn(app(OutletRequestEngine::class)->openNoo($register), $this->ar, 'REVISE', ['reason' => 'Foto buram']);
    messaged($this);
    $this->travel(1)->minutes();
    $this->sales->delete();

    foreach (range(1, 2) as $run) {
        $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();
    }

    expect(messaged($this))->toEqualCanonicalizing(['628111111102', '628111111104'])
        ->and(counts($this, $this->asm))->toBe([1, 1])
        ->and(counts($this, $this->ar))->toBe([1, 1]);
    bell($this, $this->asm)->assertJsonPath('data.0.label', 'Perlu persetujuan')
        ->assertJsonPath('data.0.body', 'Ganti Nama / Pemilik, diajukan BUDI (sudah keluar)');
    bell($this, $this->ar)->assertJsonPath('data.0.body', 'NOO, diajukan BUDI (sudah keluar)');
});

test('a message still in the queue is dropped once somebody decided', function () {
    Queue::fake();
    $request = submitRename($this);
    $jobs = Queue::pushedJobs()[SendQueuedNotifications::class] ?? [];
    $waiting = array_column($jobs, 'job');
    expect($waiting)->toHaveCount(2)
        ->and(array_column($waiting, 'queue'))->toBe(['notifications', 'notifications']);

    decideOn($request, $this->asm, 'APPROVE');
    foreach ($waiting as $job) {
        app()->call([$job, 'handle']);
    }

    expect(messaged($this))->toBe([]);
    Http::assertNothingSent();
});

test('a failed message never undoes the request', function () {
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['errors' => ['boom']], 500)]);

    expect(submitRename($this)->fresh()->status->value)->toBe('PENDING');
    expect(counts($this, $this->asm)[0])->toBe(1);
});

test('push uses the OneSignal key when there is one', function () {
    config(['services.onesignal.api_key' => 'os_v2_app_test']);
    submitRename($this);

    Http::assertSent(fn (Request $push): bool => $push->url() === 'https://api.onesignal.com/notifications'
        && $push->hasHeader('Authorization', 'Key os_v2_app_test')
        && $push['include_subscription_ids'] === [$this->asm->id_notif]
        && Str::isUuid($push['idempotency_key']));
});

test('a device rings only for the account signed in on it', function () {
    $device = $this->asm->id_notif;

    $this->actingAs($this->sales, 'sanctum')->putJson('/api/user/notification-settings', ['notif_id' => $device])->assertOk();
    expect($this->sales->fresh()->pushId())->toBe($device)->and($this->asm->fresh()->pushId())->toBeNull();

    $this->putJson('/api/user/notification-settings', ['notif_id' => 'fallback-1'])->assertUnprocessable();

    $boss = $this->scopedUser([$this->unit], ['Update:User']);
    $this->actingAs($boss, 'sanctum')->putJson("/api/users/{$this->asm->id}", ['id_notif' => $device])->assertOk();
    expect($this->asm->fresh()->pushId())->toBe($device)->and($this->sales->fresh()->pushId())->toBeNull();

    $token = $this->asm->createToken('authToken')->plainTextToken;
    $this->app['auth']->forgetGuards();
    $this->withToken($token)->postJson('/api/logout')->assertOk();
    expect($this->asm->fresh()->id_notif)->toBeNull();
});

test('a registration still running when its user signs out does not take the phone back', function () {
    $device = (string) Str::uuid();
    $token = $this->asm->createToken('authToken')->plainTextToken;
    $this->sales->usePushDevice($device);
    $this->asm->usePushDevice(null);
    Event::listen(TokenAuthenticated::class, fn (TokenAuthenticated $event) => DB::table('personal_access_tokens')->delete($event->token->id));

    $this->withToken($token)->putJson('/api/user/notification-settings', ['notif_id' => $device])->assertUnauthorized();
    expect($this->sales->fresh()->pushId())->toBe($device)->and($this->asm->fresh()->id_notif)->toBeNull();
});

test('signing out frees the phone, also when it was registered a moment before', function () {
    $this->asm->usePushDevice(null);
    $token = $this->asm->createToken('authToken')->plainTextToken;
    Event::listen(TokenAuthenticated::class, fn () => DB::table('users')->where('id', $this->asm->id)->update(['id_notif' => (string) Str::uuid()]));

    $this->withToken($token)->postJson('/api/logout')->assertOk();
    expect($this->asm->fresh()->id_notif)->toBeNull();
});

test('the next page starts where the last one ended, whatever was handled in between', function () {
    $requests = collect(range(1, 4))->map(function (int $number): OutletRequest {
        $this->outlet = $this->customer($this->unit, ['nama_outlet' => "Toko {$number}", 'kode_outlet' => "NX00{$number}", 'nama_pemilik_outlet' => 'PEMILIK', 'nomer_tlp_outlet' => '0800', 'poto_ktp' => 'outlets/ktp.jpg']);
        $this->travel(1)->minutes();

        return submitRename($this, "Toko Baru {$number}");
    });
    $first = bell($this, $this->asm, '?filter=task&per_page=2');
    decideOn($requests[3], $this->asm, 'APPROVE');
    $second = bell($this, $this->asm, '?filter=task&per_page=2&cursor='.$first->json('meta.pagination.next_cursor'));

    expect([...$first->json('data.*.outlet_request_id'), ...$second->json('data.*.outlet_request_id')])->toBe($requests->pluck('id')->reverse()->values()->all())
        ->and($second->json('meta.pagination.next_cursor'))->toBeNull();
});

test('somebody else\'s notification cannot be read or changed', function () {
    decideOn(submitRename($this), $this->asm, 'APPROVE');
    $id = bell($this, $this->sales)->json('data.0.id');

    $this->actingAs($this->rgm, 'sanctum')->postJson("/api/notifications/{$id}/read")->assertOk()->assertJsonPath('data.unread_count', 0);
    expect(counts($this, $this->sales)[0])->toBe(1);
});

test('the SAM Web bell shows the same request with a link to it', function () {
    $request = submitRename($this);
    $this->actingAs($this->asm, 'web');

    $this->get('/admin')->assertOk()->assertSeeLivewire(DatabaseNotifications::class);
    Livewire::test(DatabaseNotifications::class)
        ->assertSeeHtml('aria-label="Buka notifikasi: 1"')
        ->set('isOpen', true)
        ->assertSee(['Perlu persetujuan', 'Toko Baru (BL001)', 'Ganti Nama / Pemilik, diajukan BUDI'])
        ->assertSee('/admin/outlet-requests/'.$request->id);
});

test('the SAM Web bell offers to clear or read only what may leave it', function () {
    $offers = function (User $reader, string $status): array {
        $bell = Livewire::actingAs($reader, 'web')->test(DatabaseNotifications::class)->set('isOpen', true)->assertSee($status)->html();

        return array_map(fn (string $offer): bool => str_contains($bell, $offer), ['Tandai semua sudah dibaca', 'Bersihkan', 'fi-no-notification-close-btn']);
    };
    $request = submitRename($this);
    expect($offers($this->asm, 'Perlu persetujuan'))->toBe([false, false, false]);

    decideOn($request, $this->asm, 'APPROVE');
    expect($offers($this->asm, 'Selesai'))->toBe([false, true, true])
        ->and($offers($this->sales, 'Disetujui'))->toBe([true, true, true]);

    Livewire::actingAs($this->sales, 'web')->test(DatabaseNotifications::class)->call('markAllNotificationsAsRead');
    expect($offers($this->sales, 'Disetujui'))->toBe([false, true, true]);
});

test('the SAM Web bell cannot dismiss what still waits for a decision', function () {
    $request = submitRename($this);
    $id = bell($this, $this->asm)->json('data.0.id');
    $this->actingAs($this->asm, 'web');

    Livewire::test(DatabaseNotifications::class)
        ->call('markAllNotificationsAsRead')->assertNotified()
        ->call('clearNotifications')->assertNotified()
        ->dispatch('markedNotificationAsRead', id: $id)
        ->dispatch('notificationClosed', id: $id);
    expect(counts($this, $this->asm))->toBe([1, 1]);

    decideOn($request, $this->asm, 'APPROVE');
    $this->actingAs($this->asm, 'web');
    Livewire::test(DatabaseNotifications::class)
        ->dispatch('markedNotificationAsUnread', id: $id)->tap(fn () => expect(counts($this, $this->asm))->toBe([0, 0]))
        ->call('clearNotifications');
    bell($this, $this->asm)->assertJsonCount(0, 'data');
});

test('a new superior is asked within the hour, and the former one is done with it', function () {
    Queue::fake();
    submitRename($this);
    $waiting = array_column(Queue::pushedJobs()[SendQueuedNotifications::class], 'job');
    Queue::swap(app('queue.connection'));

    $this->sales->update(['tm_id' => $this->rgm->id]);
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 1')->assertSuccessful();

    expect(counts($this, $this->asm))->toBe([0, 0])->and(counts($this, $this->rgm))->toBe([1, 1]);
    bell($this, $this->rgm)->assertJsonPath('data.0.label', 'Perlu persetujuan');
    messaged($this);
    foreach ($waiting as $job) {
        app()->call([$job, 'handle']);
    }
    expect(messaged($this))->toBe([]);

    $this->sales->update(['tm_id' => $this->asm->id]);
    $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();
    expect(counts($this, $this->asm))->toBe([1, 1])->and(counts($this, $this->rgm))->toBe([0, 0]);
});

test('work that comes back to a superior stands on top again', function () {
    submitRename($this);
    $this->sales->update(['tm_id' => $this->rgm->id]);
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 1');
    $this->travel(1)->hours();
    $this->sales->update(['tm_id' => $this->asm->id]);
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 0');

    bell($this, $this->asm)->assertJsonPath('data.0.status', 'TODO')->assertJsonPath('data.0.created_at', now()->startOfSecond()->toJSON());
});

test('a bell that got lost is made up for, also for a NOO', function () {
    $this->pendingNoo($this->unit, $this->sales);
    DB::table('notifications')->delete();

    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 1')->assertSuccessful();

    expect(counts($this, $this->ar))->toBe([1, 1]);
});

test('a superior who is set after the request was sent takes it over from AR', function () {
    $this->sales->update(['tm_id' => null]);
    $request = submitRename($this);
    expect(counts($this, $this->ar))->toBe([1, 1]);

    $this->sales->update(['tm_id' => $this->asm->id]);
    $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();

    expect(counts($this, $this->ar))->toBe([0, 0])->and(counts($this, $this->asm))->toBe([1, 1]);
    decideOn($request, $this->asm, 'APPROVE');
    expect($request->fresh()->status->value)->toBe('APPROVED');
});

test('what a decision could not announce any more is set right within the hour', function (string $action, array $asm, array $sales) {
    $request = submitRename($this);
    messaged($this);
    $this->mock(OutletRequestNotifier::class)->shouldReceive('announce')->andThrow(new RuntimeException('process died'));
    decideOn($request, $action === 'CANCEL' ? $this->sales : $this->asm, $action, ['reason' => 'Nama salah']);
    app()->forgetInstance(OutletRequestNotifier::class);
    expect(counts($this, $this->asm))->toBe([1, 1]);

    $this->artisan('outlet-requests:ask-deciders')->assertSuccessful();
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 0')->assertSuccessful();

    expect(counts($this, $this->asm))->toBe($asm)->and(counts($this, $this->sales))->toBe($sales);
    if ($action === 'REVISE') {
        bell($this, $this->sales)->assertJsonPath('data.0.label', 'Perlu diperbaiki')
            ->assertJsonPath('data.0.body', 'Ganti Nama / Pemilik. Alasan: Nama salah');
        expect(messaged($this))->toBe(['628111111103']);
    }
})->with([
    'returned for a correction' => ['REVISE', [0, 0], [1, 1]],
    'approved' => ['APPROVE', [0, 0], [0, 0]],
    'cancelled' => ['CANCEL', [0, 0], [0, 0]],
]);

test('a message that comes late asks for nothing that is over', function () {
    $request = submitRename($this);
    decideOn($request, $this->asm, 'REVISE', ['reason' => 'Nama salah']);
    decideOn($request, $this->sales, 'CANCEL');
    messaged($this);

    app(OutletRequestNotifier::class)->announce($request->id, 'REVISION_REQUESTED', $this->asm, 'Nama salah');

    expect(counts($this, $this->sales))->toBe([0, 0])->and(messaged($this))->toBe([]);
});

test('whoever opened a step gets a lost bell back, but no message about their own work', function () {
    $second = reachable($this->scopedUser([$this->unit], [], $this->ar->role), '628111111105');
    $register = $this->pendingNoo($this->unit, $this->sales);
    app(OutletRequestEngine::class)->setCommercialTerms(OutletRequest::query()->where('register_id', $register->id)->sole(), $this->ar, 'NOO78', 1000000, approveIfNotFinal: true);
    DB::table('notifications')->delete();
    messaged($this);

    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 2')->assertSuccessful();

    expect(counts($this, $this->ar))->toBe([1, 1])->and(counts($this, $second))->toBe([1, 1])
        ->and(messaged($this))->toBe(['628111111105']);
});

test('a super admin is done with it once somebody else can decide', function () {
    $admin = reachable($this->scopedUser([], [], Role::firstOrCreate(
        ['name' => config('filament-shield.super_admin.name')],
        ['guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'all'],
    )), '628111111106');
    $this->sales->update(['tm_id' => null]);
    $this->ar->delete();
    submitRename($this);
    expect(counts($this, $admin))->toBe([1, 1]);

    $this->ar->restore();
    app()->forgetScopedInstances();
    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 1')->assertSuccessful();

    expect(counts($this, $admin))->toBe([0, 0])->and(counts($this, $this->ar))->toBe([1, 1]);
});

test('a request decided while the reminders run asks nobody any more', function () {
    $request = submitRename($this);
    $this->travel(ApprovalRequestStep::ESCALATION_DAYS)->days();
    $decided = false;
    DB::listen(function ($query) use ($request, &$decided): void {
        if (! $decided && str_starts_with($query->sql, 'select "id" from "outlet_requests" where (')) {
            $decided = true;
            decideOn($request, $this->asm, 'APPROVE');
        }
    });

    $this->artisan('outlet-requests:ask-deciders')->expectsOutput('Pemberitahuan dikirim: 0')->assertSuccessful();

    expect($decided)->toBeTrue()->and(counts($this, $this->rgm))->toBe([0, 0]);
});

test('the requester is not told the code of a customer they may not see', function () {
    $elsewhere = $this->customer($this->orgUnit('BELL_X', $this->unit['bu'], $this->unit['div']), ['kode_outlet' => 'HID001', 'nama_outlet' => 'Toko Rahasia']);
    $approver = $this->scopedUser([], [], Role::firstOrCreate(
        ['name' => config('filament-shield.super_admin.name')],
        ['guard_name' => 'web', 'can_access_web' => true, 'organizational_scope_level' => 'all'],
    ));
    $register = $this->pendingNoo($this->unit, $this->sales, ['nama_outlet' => 'Toko NOO']);

    decideOn(OutletRequest::query()->where('register_id', $register->id)->sole(), $approver, 'DUPLICATE', ['outlet_id' => $elsewhere->id, 'outlet_detail_id' => $this->primaryPoint($elsewhere)->id, 'reason' => 'Sudah ada']);

    $told = bell($this, $this->sales)->assertJsonPath('data.0.label', 'Duplikat')->assertJsonPath('data.0.title', 'Toko NOO')->json('data.0.body');
    expect($told)->toStartWith('NOO')->not->toContain('HID001')->not->toContain('Rahasia');
});

test('rejecting a NOO in the older app tells its requester once', function (?string $creator, string $tm) {
    $this->sales->update(['tm_id' => null]);
    $register = $this->pendingNoo($this->unit, $this->sales, ['tm_id' => $this->{$tm}->id]);
    if ($creator === null) {
        OutletRequest::query()->where('register_id', $register->id)->delete();
        $register->forceFill(['created_by_id' => null])->save();
    }
    Http::swap(new Factory);
    Http::fake();

    $this->ar->role->givePermissionTo(Permission::firstOrCreate(['name' => 'Reject:Register', 'guard_name' => 'web']));
    $this->actingAs($this->ar->fresh(), 'sanctum')->patchJson("/api/registers/{$register->id}/reject", ['id' => $register->id, 'status' => 'REJECTED', 'alasan' => 'Data salah'])->assertOk();

    Http::assertSentCount(1);
})->with([
    'their own TM' => ['sales', 'sales'],
    'an old one whose creator is gone' => [null, 'asm'],
]);
