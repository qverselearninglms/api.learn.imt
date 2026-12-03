<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Legacy migration (odl.esut.api -> this app), docs/legacy-migration.
 *
 * - legacy_migration_runs    one row per step run started from the super
 *                            admin screen or `php artisan odl:legacy-migrate`
 * - legacy_migration_issues  every problem a run found, per legacy record
 * - legacy_id_map            legacy (table, id) -> new (table, id); what makes
 *                            every step safe to re-run
 * - legacy_credo_payments    an exact copy of the old payment_logs and
 *                            enrollments payments (both Credo),
 *                            kept for reference and disputes. New payments
 *                            go through TransactPay only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_migration_runs', function (Blueprint $table) {
            $table->increments('id');
            $table->string('step', 30);
            $table->boolean('dry_run')->default(false);
            $table->unsignedInteger('row_limit')->nullable();
            $table->enum('status', ['queued', 'running', 'succeeded', 'failed', 'cancelled'])->default('queued');
            $table->unsignedInteger('started_by')->nullable();
            $table->unsignedInteger('pid')->nullable();
            $table->boolean('cancel_requested')->default(false);
            $table->unsignedInteger('progress_current')->default(0);
            $table->unsignedInteger('progress_total')->default(0);
            $table->string('progress_label', 120)->nullable();
            $table->json('counts')->nullable();
            $table->json('issue_counts')->nullable();
            $table->text('error')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('heartbeat_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('started_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['step', 'status']);
        });

        Schema::create('legacy_migration_issues', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('run_id');
            $table->string('step', 30);
            $table->string('entity', 40);
            $table->string('legacy_table', 60)->nullable();
            $table->string('legacy_id', 100)->nullable();
            $table->enum('severity', ['error', 'warning', 'info']);
            $table->string('code', 60);
            $table->string('message', 1000);
            $table->json('context')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->unsignedInteger('resolved_by')->nullable();
            $table->string('resolution_note', 1000)->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('run_id')->references('id')->on('legacy_migration_runs')->cascadeOnDelete();
            $table->foreign('resolved_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['step', 'severity', 'resolved_at']);
            $table->index(['legacy_table', 'legacy_id']);
            $table->index('code');
        });

        Schema::create('legacy_id_map', function (Blueprint $table) {
            $table->increments('id');
            $table->string('legacy_table', 60);
            $table->string('legacy_id', 100);
            $table->string('entity', 40);
            $table->string('new_table', 60);
            $table->unsignedInteger('new_id');
            $table->unsignedInteger('run_id')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->unique(['legacy_table', 'legacy_id', 'entity'], 'legacy_id_map_source_unique');
            $table->index(['new_table', 'new_id']);
            $table->index('entity');
        });

        Schema::create('legacy_credo_payments', function (Blueprint $table) {
            $table->increments('id');
            $table->string('source_table', 30)->default('payment_logs'); // payment_logs | enrollments (second Credo flow)
            $table->unsignedBigInteger('legacy_id');                     // id in source_table
            $table->unsignedBigInteger('legacy_user_id')->nullable();    // payment_logs.user_id (as stored); null for enrollments
            $table->string('legacy_reg_number', 100)->nullable();        // enrollments.reg_number
            $table->string('legacy_email', 255)->nullable();             // enrollments.email
            $table->string('legacy_person_table', 40)->nullable();      // application_payments | users
            $table->unsignedInteger('user_id')->nullable();              // new users.id, once matched
            $table->string('payment_type', 255);
            $table->string('fee_category', 20)->nullable();              // APPLICATION | ACCEPTANCE | TUITION
            $table->decimal('amount', 12, 2);
            $table->string('reference', 255);
            $table->string('status', 255);
            $table->string('mode', 20)->nullable();
            $table->string('academic_session', 100)->nullable();
            $table->string('academic_semester', 100)->nullable();
            $table->unsignedInteger('invoice_id')->nullable();          // new invoice it was credited to
            $table->unsignedInteger('payment_id')->nullable();          // new payments row created for it
            $table->string('import_status', 30)->default('ARCHIVED');   // ARCHIVED | IMPORTED | NOT_PAID | NO_PERSON | UNKNOWN_TYPE | NO_FEE_TYPE
            $table->dateTime('legacy_created_at')->nullable();
            $table->dateTime('legacy_updated_at')->nullable();
            $table->dateTime('legacy_deleted_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('invoice_id')->references('id')->on('invoices')->nullOnDelete();
            $table->foreign('payment_id')->references('id')->on('payments')->nullOnDelete();
            $table->unique(['source_table', 'legacy_id']);
            $table->index('reference');
            $table->index('import_status');
            $table->index(['legacy_person_table', 'legacy_user_id']);
        });

        // Every row of every business table of the old database, verbatim
        // (soft-deleted rows included). Whatever has no column in this app
        // is still here, so nothing is lost. Written by the "archive" step.
        Schema::create('legacy_archive_rows', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('legacy_table', 64);
            $table->string('legacy_id', 100);
            $table->json('data');
            $table->char('row_hash', 64);                                // sha256 of the row, to detect changes on re-run
            $table->dateTime('legacy_deleted_at')->nullable();
            $table->unsignedInteger('run_id')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->unique(['legacy_table', 'legacy_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_archive_rows');
        Schema::dropIfExists('legacy_credo_payments');
        Schema::dropIfExists('legacy_id_map');
        Schema::dropIfExists('legacy_migration_issues');
        Schema::dropIfExists('legacy_migration_runs');
    }
};
