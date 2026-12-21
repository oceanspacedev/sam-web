<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A prospect plan that could not move to its new master because the sales
 * already planned or visited that master in the week is merged: it stays,
 * with its history, but no longer counts as a separate target.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plan_visits', function (Blueprint $table) {
            $table->timestamp('merged_at')->nullable()->after('review_flagged_at');
            // No foreign key: on SQLite one would rebuild plan_visits and lose the
            // marker comments other migrations keep on its indexes. Plans are soft-deleted.
            $table->unsignedBigInteger('merged_into_plan_id')->nullable()->after('merged_at')->index();
        });
    }

    public function down(): void
    {
        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropIndex(['merged_into_plan_id']);
            $table->dropColumn(['merged_into_plan_id', 'merged_at']);
        });
    }
};
