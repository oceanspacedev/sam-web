<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The column is new and empty. With the check off, MySQL adds the key without copying visits.
        Schema::withoutForeignKeyConstraints(fn () => Schema::table('visits', function (Blueprint $table) {
            $table->foreignId('manual_request_id')->nullable()->unique()->constrained('outlet_requests')->nullOnDelete();
        }));
    }

    public function down(): void
    {
        Schema::table('visits', function (Blueprint $table) {
            $table->dropForeign(['manual_request_id']);
            $table->dropUnique(['manual_request_id']);
            $table->dropColumn('manual_request_id');
        });
    }
};
