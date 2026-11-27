<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Weekly plan cut-off and Plan Visit report rules, per hierarchy level like
 * plan_visit_min_days. Every column is NULL ("follow the level above"); with
 * nothing set the resolver uses the former config values (Rabu 17:00, status
 * 90/70, porsi 70/50, LEAD/NOO counted), so behaviour does not change.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'plan_cutoff_day',
        'plan_cutoff_time',
        'report_include_registers',
        'report_status_success_min',
        'report_status_warning_min',
        'report_porsi_success_min',
        'report_porsi_warning_min',
    ];

    public function up(): void
    {
        Schema::table('system_settings', function (Blueprint $table) {
            // 0 = Senin ... 6 = Minggu.
            $table->unsignedTinyInteger('plan_cutoff_day')->nullable()->after('plan_visit_min_days');
            // "HH:MM", application timezone.
            $table->string('plan_cutoff_time', 5)->nullable()->after('plan_cutoff_day');
            $table->boolean('report_include_registers')->nullable()->after('plan_cutoff_time');
            $table->unsignedTinyInteger('report_status_success_min')->nullable()->after('report_include_registers');
            $table->unsignedTinyInteger('report_status_warning_min')->nullable()->after('report_status_success_min');
            $table->unsignedTinyInteger('report_porsi_success_min')->nullable()->after('report_status_warning_min');
            $table->unsignedTinyInteger('report_porsi_warning_min')->nullable()->after('report_porsi_success_min');
        });
    }

    public function down(): void
    {
        Schema::table('system_settings', function (Blueprint $table) {
            $table->dropColumn(self::COLUMNS);
        });
    }
};
