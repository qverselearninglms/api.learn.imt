<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Instance reset (proposal, 2026-10-05) §1 — the feature's own 4 run-state
 * tables. None of them has a foreign key to any table the reset itself can
 * clear (including `users`) — a user reference is a plain id plus a name
 * snapshot, so a later normal account deletion is never blocked by, and
 * never cascades into, the run history (SCHEMA_CHANGES.md §1's own rule).
 * These 4 tables are RUN-STATE in the reset's own catalogue — never cleared
 * by a reset, never counted in any preview.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instance_reset_state', function (Blueprint $table) {
            $table->tinyInteger('id')->unsigned()->primary();
            $table->boolean('locked')->default(false);
            $table->dateTime('locked_at')->nullable();
            $table->unsignedBigInteger('locked_by_user_id')->nullable();
            $table->string('locked_by_name')->nullable();
            $table->unsignedBigInteger('active_run_id')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();
        });

        DB::table('instance_reset_state')->insert([
            'id' => 1, 'locked' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        Schema::create('instance_reset_runs', function (Blueprint $table) {
            $table->id();
            $table->char('preview_id', 36);
            $table->enum('status', ['queued', 'running', 'completed', 'failed', 'partially_failed'])->default('queued');
            $table->json('requested_groups');
            $table->json('resolved_groups');
            $table->boolean('is_clear_all')->default(false);
            $table->unsignedBigInteger('total_rows')->default(0);
            $table->unsignedBigInteger('deleted_rows')->default(0);
            $table->unsignedBigInteger('started_by_user_id');
            $table->string('started_by_name');
            $table->string('confirmation_text');
            $table->json('survivor_user_ids');
            $table->string('moodle_site_url', 500)->nullable();
            $table->string('backup_ref', 500)->nullable();
            $table->unsignedBigInteger('backup_bytes')->nullable();
            $table->char('backup_sha256', 64)->nullable();
            $table->string('error_code', 60)->nullable();
            $table->text('error')->nullable();
            $table->dateTime('started_at');
            $table->dateTime('running_at')->nullable();
            $table->dateTime('heartbeat_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('created_at')->nullable();
            $table->dateTime('updated_at')->nullable();

            $table->index('status');
            $table->index('started_at');
        });

        Schema::create('instance_reset_run_steps', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('run_id');
            $table->unsignedInteger('seq');
            $table->string('group_key', 40);
            $table->string('target', 120);
            $table->enum('phase', ['moodle', 'delete', 'reseed']);
            $table->enum('status', ['pending', 'running', 'done', 'failed', 'skipped'])->default('pending');
            $table->unsignedBigInteger('total')->default(0);
            $table->unsignedBigInteger('deleted')->default(0);
            $table->text('error')->nullable();
            $table->json('detail')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();

            $table->foreign('run_id')->references('id')->on('instance_reset_runs');
            $table->unique(['run_id', 'seq']);
            $table->index(['run_id', 'status']);
        });

        Schema::create('instance_reset_previews', function (Blueprint $table) {
            $table->char('id', 36)->primary();
            $table->unsignedBigInteger('created_by_user_id');
            $table->json('requested_groups');
            $table->json('resolved_groups');
            $table->boolean('is_clear_all')->default(false);
            $table->json('tables');
            $table->json('moodle');
            $table->json('survivor_user_ids');
            $table->unsignedBigInteger('total_rows');
            $table->json('warnings');
            $table->dateTime('expires_at');
            $table->dateTime('consumed_at')->nullable();
            $table->unsignedBigInteger('consumed_by_run_id')->nullable();
            $table->dateTime('created_at')->nullable();

            $table->index('expires_at');
            $table->index(['created_by_user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('instance_reset_previews');
        Schema::dropIfExists('instance_reset_run_steps');
        Schema::dropIfExists('instance_reset_runs');
        Schema::dropIfExists('instance_reset_state');
    }
};
