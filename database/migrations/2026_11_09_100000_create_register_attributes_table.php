<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('register_attributes')) {
            Schema::create('register_attributes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('system_setting_id')->constrained('system_settings')->cascadeOnDelete();
                $table->string('key', 64);
                $table->string('label');
                $table->string('type', 20)->default('text');
                $table->json('options')->nullable();
                // hidden | optional | required, per register type
                $table->string('lead_requirement', 10)->default('optional');
                $table->string('noo_requirement', 10)->default('optional');
                $table->string('placeholder')->nullable();
                $table->string('helper_text')->nullable();
                $table->string('suffix', 32)->nullable();
                $table->integer('min_value')->nullable();
                $table->integer('max_value')->nullable();
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->unique(['system_setting_id', 'key']);
            });
        }

        foreach (['registers', 'outlets'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, 'custom_attributes')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->json('custom_attributes')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['registers', 'outlets'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'custom_attributes')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->dropColumn('custom_attributes');
                });
            }
        }

        Schema::dropIfExists('register_attributes');
    }
};
