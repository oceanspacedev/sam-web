<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('registers', function (Blueprint $table) {
            // Null for app releases that send none; a unique index allows any number of nulls.
            $table->uuid('client_request_id')->nullable();
            $table->unique(['created_by_id', 'client_request_id']);
        });
    }

    public function down(): void
    {
        Schema::table('registers', function (Blueprint $table) {
            $table->dropUnique(['created_by_id', 'client_request_id']);
            $table->dropColumn('client_request_id');
        });
    }
};
