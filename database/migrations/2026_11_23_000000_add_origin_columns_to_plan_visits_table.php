<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Records where each plan visit came from, so a plan can be traced to the
 * person who made it:
 * - created_by: the user who created the plan (the sales themself, or a manager).
 * - source: app (sales from the mobile app), web (admin form) or import (Excel upload).
 * - deleted_by: the user who deleted it.
 *
 * Existing rows stay NULL: their origin was never recorded and is not guessed.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_visits', function (Blueprint $table) {
            $table->foreignId('created_by')->nullable()->after('user_id')->constrained('users')->nullOnDelete();
            $table->string('source', 16)->nullable()->after('created_by')->index();
            $table->foreignId('deleted_by')->nullable()->after('deleted_at')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('deleted_by');
            $table->dropIndex(['source']);
            $table->dropColumn('source');
            $table->dropConstrainedForeignId('created_by');
        });
    }
};
