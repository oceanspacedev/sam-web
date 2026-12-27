<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

return new class extends Migration
{
    private const PERMISSIONS = ['ViewAny:SupportTicket', 'Reply:SupportTicket'];

    public function up(): void
    {
        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->string('category', 32);
            $table->string('status', 16)->index();
            $table->string('source', 16);
            $table->string('client_request_id', 64);
            $table->string('title');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reporter_name');
            $table->json('reporter')->nullable();
            $table->json('device')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->unique(['source', 'client_request_id']);
        });

        Schema::create('support_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->string('client_request_id', 64)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name');
            $table->boolean('from_staff');
            $table->text('body');
            $table->json('attachments')->nullable();
            $table->timestamps();
            $table->unique(['support_ticket_id', 'client_request_id']);
        });

        Schema::create('helpdesk_tokens', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->foreignId('created_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
        });

        $this->grantToOffice();
    }

    public function down(): void
    {
        Schema::dropIfExists('helpdesk_tokens');
        Schema::dropIfExists('support_messages');
        Schema::dropIfExists('support_tickets');

        if (Schema::hasTable('permissions') && Schema::hasTable('role_has_permissions')) {
            $ids = DB::table('permissions')->whereIn('name', self::PERMISSIONS)->pluck('id');
            DB::table('role_has_permissions')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
            app(PermissionRegistrar::class)->forgetCachedPermissions();
        }
    }

    /**
     * Whoever resets outlets and watches every request already helps the field:
     * admin and data support, not the superiors who only reset.
     */
    private function grantToOffice(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('role_has_permissions')) {
            return;
        }

        $holdersOf = fn (string $name) => DB::table('role_has_permissions')
            ->whereIn('permission_id', DB::table('permissions')->where('name', $name)->whereNull('deleted_at')->select('id'))
            ->pluck('role_id');
        $roleIds = $holdersOf('Reset:Outlet')->intersect($holdersOf('ViewAny:OutletRequest'))->unique();

        foreach (self::PERMISSIONS as $name) {
            if (DB::table('permissions')->where('name', $name)->exists()) {
                continue;
            }

            $permissionId = DB::table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
            DB::table('role_has_permissions')->insert($roleIds->map(fn ($roleId): array => [
                'permission_id' => $permissionId, 'role_id' => $roleId, 'created_at' => now(), 'updated_at' => now(),
            ])->values()->all());
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
