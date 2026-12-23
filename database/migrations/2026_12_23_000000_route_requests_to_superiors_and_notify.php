<?php

use App\Services\OutletRequests\ApprovalRouteResolver;
use App\Services\OutletRequests\OutletRequestAuthority;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_request_steps', function (Blueprint $table) {
            $table->boolean('by_superior')->default(false)->after('permission');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('whatsapp_notifications')->default(true)->after('whatsapp_verified_at');
            $table->index('id_notif');
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('outlet_request_id')->nullable()->virtualAs("json_extract(data, '$.outlet_request_id')");
            $table->index(['outlet_request_id', 'read_at']);
        });

        // A phone that several accounts signed in on would ring for all of them.
        // Each gets its own back the next time the app opens or signs in.
        $shared = DB::table('users')->whereNotNull('id_notif')->groupBy('id_notif')->havingRaw('count(*) > 1')->pluck('id_notif');
        DB::table('users')->whereIn('id_notif', $shared)->update(['id_notif' => null]);
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropIndex(['outlet_request_id', 'read_at']);
        });

        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('outlet_request_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['id_notif']);
            $table->dropColumn('whatsapp_notifications');
        });

        // Without the column nobody could decide these any more: they go to AR, as before.
        DB::table('approval_request_steps')->where('by_superior', true)
            ->update(['permission' => OutletRequestAuthority::DECIDE, 'role_name' => ApprovalRouteResolver::DEFAULT_LABEL]);

        Schema::table('approval_request_steps', function (Blueprint $table) {
            $table->dropColumn('by_superior');
        });
    }
};
