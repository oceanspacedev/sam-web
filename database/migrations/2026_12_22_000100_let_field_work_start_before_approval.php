<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The column is new and empty. With the check off, MySQL adds the key without copying visits.
        Schema::withoutForeignKeyConstraints(fn () => Schema::table('visits', function (Blueprint $table) {
            $table->foreignId('outlet_request_id')->nullable()->constrained('outlet_requests')->nullOnDelete();
        }));

        Schema::table('approval_request_steps', function (Blueprint $table) {
            $table->timestamp('pending_since')->nullable();
        });

        DB::table('approval_request_steps')->where('status', 'PENDING')->update(['pending_since' => DB::raw('updated_at')]);
    }

    public function down(): void
    {
        Schema::table('approval_request_steps', function (Blueprint $table) {
            $table->dropColumn('pending_since');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outlet_request_id');
        });
    }
};
