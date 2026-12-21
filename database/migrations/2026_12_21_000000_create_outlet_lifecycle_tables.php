<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Outlet lifecycle (Skema-Outlet-SAM.md): one customer master, many points
 * (outlet_details), and one approval queue for every change (outlet_requests).
 *
 * Additive only. Every existing master keeps its id and columns, and gets one
 * detail built from its own physical data, with the same id-free history.
 * Codes are reserved per division through `code_key`. A legacy duplicate
 * code keeps its row and data; only the oldest row of the group reserves the
 * code, the others are flagged DUPLICATE_CODE for review. Codes with a -CBn
 * suffix are flagged BRANCH_CODE and never merged automatically.
 * Old visits keep outlet_detail_id null: the point they were made at is unknown.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->string('operational_status', 24)->default('ACTIVE')->after('status_outlet')->index();
            $table->string('limit_mode', 16)->default('SHARED')->after('limit');
            $table->unsignedInteger('version')->default(1);
            $table->string('code_key')->nullable()->after('kode_outlet');
            $table->string('legacy_review', 32)->nullable()->index();
            $table->text('status_reason')->nullable();
            $table->date('reopen_on')->nullable();
            $table->timestamp('status_changed_at')->nullable();
        });

        Schema::create('outlet_details', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->string('name');
            $table->string('operational_status', 24)->default('ACTIVE');
            $table->foreignId('badanusaha_id')->nullable();
            $table->foreignId('divisi_id')->nullable();
            $table->foreignId('region_id')->nullable();
            $table->foreignId('cluster_id')->nullable();
            $table->string('distric')->nullable();
            $table->text('alamat_outlet')->nullable();
            $table->string('latlong')->nullable();
            $table->integer('radius')->nullable();
            $table->string('poto_shop_sign')->nullable();
            $table->string('poto_depan')->nullable();
            $table->string('poto_kiri')->nullable();
            $table->string('poto_kanan')->nullable();
            $table->string('video')->nullable();
            $table->bigInteger('limit')->nullable();
            $table->text('status_reason')->nullable();
            $table->date('reopen_on')->nullable();
            $table->timestamp('status_changed_at')->nullable();
            $table->foreignId('source_register_id')->nullable()->constrained('registers')->nullOnDelete();
            $table->unsignedBigInteger('source_request_id')->nullable()->index();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();

            $table->index(['outlet_id', 'operational_status']);
            $table->index(['divisi_id', 'region_id', 'cluster_id']);
        });

        Schema::table('registers', function (Blueprint $table) {
            $table->foreignId('matched_outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->string('match_result', 16)->nullable();
        });

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->string('review_reason')->nullable();
            $table->timestamp('review_flagged_at')->nullable();
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->foreignId('outlet_detail_id')->nullable()->constrained('outlet_details')->nullOnDelete();
            $table->json('outlet_detail_snapshot')->nullable();
        });

        Schema::create('approval_workflows', function (Blueprint $table) {
            $table->id();
            $table->foreignId('badanusaha_id')->nullable()->constrained('badan_usahas')->cascadeOnDelete();
            $table->foreignId('divisi_id')->nullable()->constrained('divisions')->cascadeOnDelete();
            $table->string('request_type', 32);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['badanusaha_id', 'divisi_id', 'request_type'], 'approval_workflows_scope_type_unique');
        });

        Schema::create('approval_workflow_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('approval_workflow_id')->constrained('approval_workflows')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['approval_workflow_id', 'position']);
        });

        Schema::create('outlet_requests', function (Blueprint $table) {
            $table->id();
            $table->string('type', 32);
            $table->string('status', 16)->index();
            $table->foreignId('requested_by_id')->constrained('users');
            $table->uuid('client_request_id');
            $table->foreignId('register_id')->nullable()->constrained('registers')->nullOnDelete();
            $table->foreignId('outlet_id')->nullable()->constrained('outlets')->nullOnDelete();
            $table->foreignId('outlet_detail_id')->nullable()->constrained('outlet_details')->nullOnDelete();
            $table->foreignId('parent_request_id')->nullable()->constrained('outlet_requests')->nullOnDelete();
            $table->foreignId('observation_id')->nullable();
            $table->foreignId('badanusaha_id')->nullable();
            $table->foreignId('divisi_id')->nullable();
            $table->foreignId('region_id')->nullable();
            $table->foreignId('cluster_id')->nullable();
            $table->text('reason')->nullable();
            $table->json('payload')->nullable();
            $table->json('before')->nullable();
            $table->json('evidence')->nullable();
            $table->json('target_versions')->nullable();
            $table->json('result')->nullable();
            $table->unsignedSmallInteger('revision')->default(1);
            $table->string('route', 16)->default('WORKFLOW');
            $table->string('open_key')->nullable()->unique();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['requested_by_id', 'client_request_id']);
            $table->index(['outlet_id', 'status']);
            $table->index(['register_id', 'status']);
            $table->index(['divisi_id', 'status']);
        });

        Schema::create('approval_request_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_request_id')->constrained('outlet_requests')->cascadeOnDelete();
            $table->unsignedSmallInteger('revision');
            $table->unsignedSmallInteger('position');
            $table->foreignId('role_id')->nullable()->constrained('roles')->nullOnDelete();
            $table->string('role_name');
            $table->string('permission')->nullable();
            $table->string('status', 16);
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->unique(['outlet_request_id', 'revision', 'position'], 'approval_request_steps_revision_position_uq');
            $table->index(['status', 'role_id']);
        });

        Schema::create('outlet_request_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_request_id')->constrained('outlet_requests')->cascadeOnDelete();
            $table->string('event', 32);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('actor_name')->nullable();
            $table->text('reason')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['outlet_request_id', 'id']);
        });

        Schema::create('outlet_observations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('outlet_id')->constrained('outlets')->cascadeOnDelete();
            $table->foreignId('outlet_detail_id')->constrained('outlet_details')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users');
            $table->uuid('client_request_id');
            $table->text('reason');
            $table->string('latlong')->nullable();
            $table->json('evidence')->nullable();
            $table->foreignId('follow_up_request_id')->nullable()->constrained('outlet_requests')->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'client_request_id']);
            $table->index(['outlet_id', 'created_at']);
        });

        Schema::table('outlet_change_archives', function (Blueprint $table) {
            $table->foreignId('outlet_request_id')->nullable()->constrained('outlet_requests')->nullOnDelete();
            $table->foreignId('outlet_detail_id')->nullable()->constrained('outlet_details')->nullOnDelete();
        });

        $this->backfillDetails();
        $this->backfillCodeKeys();

        Schema::table('outlets', function (Blueprint $table) {
            $table->unique(['divisi_id', 'code_key'], 'outlets_divisi_code_key_unique');
        });
    }

    public function down(): void
    {
        Schema::table('outlets', function (Blueprint $table) {
            $table->dropUnique('outlets_divisi_code_key_unique');
        });

        Schema::table('outlet_change_archives', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outlet_detail_id');
            $table->dropConstrainedForeignId('outlet_request_id');
        });

        Schema::table('visits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('outlet_detail_id');
            $table->dropColumn('outlet_detail_snapshot');
        });

        Schema::table('plan_visits', function (Blueprint $table) {
            $table->dropColumn(['review_reason', 'review_flagged_at']);
        });

        Schema::table('registers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('matched_outlet_id');
            $table->dropColumn('match_result');
        });

        Schema::dropIfExists('outlet_observations');
        Schema::dropIfExists('outlet_request_events');
        Schema::dropIfExists('approval_request_steps');
        Schema::dropIfExists('outlet_requests');
        Schema::dropIfExists('approval_workflow_steps');
        Schema::dropIfExists('approval_workflows');
        Schema::dropIfExists('outlet_details');

        Schema::table('outlets', function (Blueprint $table) {
            $table->dropIndex(['operational_status']);
            $table->dropIndex(['legacy_review']);
            $table->dropColumn([
                'operational_status',
                'limit_mode',
                'version',
                'code_key',
                'legacy_review',
                'status_reason',
                'reopen_on',
                'status_changed_at',
            ]);
        });
    }

    /** One detail per master that has none yet, copied from the master's own columns. */
    private function backfillDetails(): void
    {
        DB::table('outlets')
            ->whereNotExists(fn ($query) => $query->select(DB::raw(1))
                ->from('outlet_details')
                ->whereColumn('outlet_details.outlet_id', 'outlets.id'))
            ->orderBy('id')
            ->chunkById(500, function ($outlets): void {
                DB::table('outlet_details')->insert($outlets->map(fn (object $outlet): array => [
                    'outlet_id' => $outlet->id,
                    'name' => $outlet->nama_outlet,
                    'operational_status' => 'ACTIVE',
                    'badanusaha_id' => $outlet->badanusaha_id,
                    'divisi_id' => $outlet->divisi_id,
                    'region_id' => $outlet->region_id,
                    'cluster_id' => $outlet->cluster_id,
                    'distric' => $outlet->distric,
                    'alamat_outlet' => $outlet->alamat_outlet,
                    'latlong' => $outlet->latlong,
                    'radius' => $outlet->radius,
                    'poto_shop_sign' => $outlet->poto_shop_sign,
                    'poto_depan' => $outlet->poto_depan,
                    'poto_kiri' => $outlet->poto_kiri,
                    'poto_kanan' => $outlet->poto_kanan,
                    'video' => $outlet->video,
                    'limit' => null,
                    'source_register_id' => $outlet->register_id,
                    'version' => 1,
                    'created_at' => $outlet->created_at,
                    'updated_at' => $outlet->updated_at,
                ])->all());
            });
    }

    /**
     * Reserves each code once per division, soft-deleted masters included.
     * The oldest row of a duplicate group keeps the code; the others keep their
     * data and are flagged for review instead of being renamed or merged.
     */
    private function backfillCodeKeys(): void
    {
        $taken = [];

        DB::table('outlets')
            ->whereNull('code_key')
            ->orderBy('id')
            ->chunkById(1000, function ($outlets) use (&$taken): void {
                foreach ($outlets as $outlet) {
                    $key = mb_strtoupper(trim((string) $outlet->kode_outlet));
                    $groupKey = $outlet->divisi_id.'|'.$key;
                    $isBranch = preg_match('/-CB\d+$/i', $key) === 1;

                    if ($key === '' || isset($taken[$groupKey]) || $this->codeIsTaken((int) $outlet->divisi_id, $key)) {
                        DB::table('outlets')->where('id', $outlet->id)->update(['legacy_review' => 'DUPLICATE_CODE']);

                        continue;
                    }

                    $taken[$groupKey] = true;
                    DB::table('outlets')->where('id', $outlet->id)->update([
                        'code_key' => $key,
                        'legacy_review' => $isBranch ? 'BRANCH_CODE' : null,
                    ]);
                }
            });
    }

    private function codeIsTaken(int $divisiId, string $key): bool
    {
        return DB::table('outlets')->where('divisi_id', $divisiId)->where('code_key', $key)->exists();
    }
};
