<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * NULL rule values mean "follow the parent level". Before, a lower-level
 * setting (e.g. a region created only to add register attributes) stored the
 * defaults (no register visit, H+3, 100 m) and silently overrode its parent.
 * Existing rows keep their explicit values, so behaviour does not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('system_settings', function (Blueprint $table) {
            $table->boolean('allow_register_visit')->nullable()->default(null)->change();
            $table->integer('default_register_radius')->nullable()->default(null)->change();
            $table->unsignedTinyInteger('plan_visit_min_days')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        DB::table('system_settings')->update([
            'allow_register_visit' => DB::raw('COALESCE(allow_register_visit, 0)'),
            'default_register_radius' => DB::raw('COALESCE(default_register_radius, 100)'),
            'plan_visit_min_days' => DB::raw('COALESCE(plan_visit_min_days, 3)'),
        ]);

        Schema::table('system_settings', function (Blueprint $table) {
            $table->boolean('allow_register_visit')->nullable(false)->default(false)->change();
            $table->integer('default_register_radius')->nullable(false)->default(100)->change();
            $table->unsignedTinyInteger('plan_visit_min_days')->nullable(false)->default(3)->change();
        });
    }
};
