<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Fee module spec update (fee_README.md / fee_workflow.md): FeeType gains
 * eligibility-scoping fields + category, Invoice gains amountPaid + sessionId
 * + a WAIVED status, and the (userId, feeTypeId, sessionId) uniqueness moves
 * from a bare `name` unique to a scoped composite. Admission module spec
 * update: ApplicationStatus renamed SUBMITTED/UNDER_REVIEW/ADMITTED/REJECTED
 * -> pending/under_review/approved/denied (existing rows are data-migrated,
 * not just retyped), plus a new one-to-many ApplicationAcademicRecord table.
 *
 * Enum widen/narrow uses raw DB::statement (doctrine/dbal isn't installed,
 * so Blueprint::change() isn't available) -- same pattern as
 * 2026_07_29_152259_alter_admissions_matric_number_nullable.php. Everything
 * else (new columns, new tables, index/unique changes) uses plain Blueprint
 * calls, which don't need dbal.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Guarded per-block: MySQL DDL auto-commits (no transactional rollback on
        // failure), so a prior partial run of this file can leave some blocks
        // already applied. Each block below checks its own "already done" marker
        // before running, making a re-run after a partial failure safe.
        if (!Schema::hasColumn('fee_types', 'category')) {
        Schema::table('fee_types', function (Blueprint $table) {
            $table->dropUnique(['name']);
            $table->enum('category', ['APPLICATION', 'ACCEPTANCE', 'TUITION', 'HOSTEL', 'CLEARANCE', 'OTHER'])
                ->default('OTHER')->after('description');
            $table->unsignedInteger('session_id')->nullable()->after('is_active');
            $table->unsignedInteger('program_id')->nullable()->after('session_id');
            $table->unsignedInteger('level_id')->nullable()->after('program_id');
            $table->enum('student_type', ['NEW', 'RETURNING', 'ALL'])->default('ALL')->after('level_id');
            $table->boolean('is_mandatory')->default(true)->after('student_type');
            $table->boolean('allow_installments')->default(false)->after('is_mandatory');
            $table->dateTime('default_due_date')->nullable()->after('allow_installments');

            $table->foreign('session_id')->references('id')->on('academic_sessions');
            $table->foreign('program_id')->references('id')->on('programs');
            $table->foreign('level_id')->references('id')->on('levels');
            $table->index('session_id');
            $table->index('program_id');
            $table->index('level_id');
            $table->index('is_active');
        });

        // Backfill category for the three well-known seeded fee types by name.
        DB::table('fee_types')->where('name', 'Application Fee')->update(['category' => 'APPLICATION']);
        DB::table('fee_types')->where('name', 'Acceptance Fee')->update(['category' => 'ACCEPTANCE']);
        DB::table('fee_types')->where('name', 'Tuition Fee')->update(['category' => 'TUITION']);

        Schema::table('invoices', function (Blueprint $table) {
            $table->unsignedInteger('session_id')->nullable()->after('student_id');
            $table->decimal('amount_paid', 12, 2)->default(0)->after('amount');
            $table->foreign('session_id')->references('id')->on('academic_sessions');
            $table->index('session_id');
            $table->index('status');
        });

        // Backfill amount_paid from completed payments, matching PaymentService::totalPaid()'s definition.
        DB::statement(<<<'SQL'
            UPDATE invoices i
            SET amount_paid = COALESCE(
                (SELECT SUM(p.amount) FROM payments p WHERE p.invoice_id = i.id AND p.status = 'COMPLETED'),
                0
            )
        SQL);

        DB::statement("ALTER TABLE invoices MODIFY status ENUM('PENDING','PARTIALLY_PAID','PAID','OVERDUE','CANCELLED','WAIVED') NOT NULL DEFAULT 'PENDING'");

        $duplicates = DB::select(<<<'SQL'
            SELECT user_id, fee_type_id, session_id, COUNT(*) AS cnt
            FROM invoices
            WHERE session_id IS NOT NULL
            GROUP BY user_id, fee_type_id, session_id
            HAVING COUNT(*) > 1
        SQL);

        if (empty($duplicates)) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->unique(['user_id', 'fee_type_id', 'session_id']);
            });
        } else {
            fwrite(STDERR, "[migration] Skipped invoices (user_id, fee_type_id, session_id) unique constraint: "
                . count($duplicates) . " duplicate group(s) already exist. Resolve manually, then add the constraint.\n");
        }

        Schema::create('fee_generation_jobs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('fee_type_id');
            $table->enum('status', ['QUEUED', 'RUNNING', 'DONE', 'FAILED'])->default('QUEUED');
            $table->unsignedInteger('eligible_count')->default(0);
            $table->unsignedInteger('processed_count')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->text('error')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('fee_type_id')->references('id')->on('fee_types')->cascadeOnDelete();
            $table->index('fee_type_id');
            $table->index('status');
        });
        } // end fee_types/invoices/fee_generation_jobs guard

        if (!Schema::hasTable('application_academic_records')) {
        // ApplicationStatus rename: MySQL enum member comparison is case-insensitive
        // under this column's collation, so 'UNDER_REVIEW' and 'under_review' can't
        // coexist in one ALTER -- stage through case-distinct temp markers first,
        // narrow away the old uppercase members, then relabel to the final lowercase set.
        DB::statement("ALTER TABLE admission_applications MODIFY status ENUM('SUBMITTED','UNDER_REVIEW','ADMITTED','REJECTED','PENDING_TMP','UNDER_REVIEW_TMP','APPROVED_TMP','DENIED_TMP') NOT NULL DEFAULT 'SUBMITTED'");
        DB::table('admission_applications')->where('status', 'SUBMITTED')->update(['status' => 'PENDING_TMP']);
        DB::table('admission_applications')->where('status', 'UNDER_REVIEW')->update(['status' => 'UNDER_REVIEW_TMP']);
        DB::table('admission_applications')->where('status', 'ADMITTED')->update(['status' => 'APPROVED_TMP']);
        DB::table('admission_applications')->where('status', 'REJECTED')->update(['status' => 'DENIED_TMP']);
        DB::statement("ALTER TABLE admission_applications MODIFY status ENUM('PENDING_TMP','UNDER_REVIEW_TMP','APPROVED_TMP','DENIED_TMP') NOT NULL DEFAULT 'PENDING_TMP'");
        DB::table('admission_applications')->where('status', 'PENDING_TMP')->update(['status' => 'pending']);
        DB::table('admission_applications')->where('status', 'UNDER_REVIEW_TMP')->update(['status' => 'under_review']);
        DB::table('admission_applications')->where('status', 'APPROVED_TMP')->update(['status' => 'approved']);
        DB::table('admission_applications')->where('status', 'DENIED_TMP')->update(['status' => 'denied']);
        DB::statement("ALTER TABLE admission_applications MODIFY status ENUM('pending','under_review','approved','denied') NOT NULL DEFAULT 'pending'");

        Schema::create('application_academic_records', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('application_id');
            $table->string('institution', 200);
            $table->string('qualification', 100);
            $table->string('year_obtained', 4);
            $table->string('grade', 50);
            $table->string('certificate_url')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('application_id')->references('id')->on('admission_applications')->cascadeOnDelete();
            $table->index('application_id');
        });
        } // end admission_applications/application_academic_records guard
    }

    public function down(): void
    {
        Schema::dropIfExists('application_academic_records');

        DB::statement("ALTER TABLE admission_applications MODIFY status ENUM('pending','under_review','approved','denied','PENDING_TMP','UNDER_REVIEW_TMP','APPROVED_TMP','DENIED_TMP') NOT NULL DEFAULT 'pending'");
        DB::table('admission_applications')->where('status', 'pending')->update(['status' => 'PENDING_TMP']);
        DB::table('admission_applications')->where('status', 'under_review')->update(['status' => 'UNDER_REVIEW_TMP']);
        DB::table('admission_applications')->where('status', 'approved')->update(['status' => 'APPROVED_TMP']);
        DB::table('admission_applications')->where('status', 'denied')->update(['status' => 'DENIED_TMP']);
        DB::statement("ALTER TABLE admission_applications MODIFY status ENUM('PENDING_TMP','UNDER_REVIEW_TMP','APPROVED_TMP','DENIED_TMP') NOT NULL DEFAULT 'PENDING_TMP'");
        DB::table('admission_applications')->where('status', 'PENDING_TMP')->update(['status' => 'SUBMITTED']);
        DB::table('admission_applications')->where('status', 'UNDER_REVIEW_TMP')->update(['status' => 'UNDER_REVIEW']);
        DB::table('admission_applications')->where('status', 'APPROVED_TMP')->update(['status' => 'ADMITTED']);
        DB::table('admission_applications')->where('status', 'DENIED_TMP')->update(['status' => 'REJECTED']);
        DB::statement("ALTER TABLE admission_applications MODIFY status ENUM('SUBMITTED','UNDER_REVIEW','ADMITTED','REJECTED') NOT NULL DEFAULT 'SUBMITTED'");

        Schema::dropIfExists('fee_generation_jobs');

        Schema::table('invoices', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'fee_type_id', 'session_id']);
        });
        DB::statement("ALTER TABLE invoices MODIFY status ENUM('PENDING','PARTIALLY_PAID','PAID','OVERDUE','CANCELLED') NOT NULL DEFAULT 'PENDING'");
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropForeign(['session_id']);
            $table->dropColumn(['session_id', 'amount_paid']);
        });

        Schema::table('fee_types', function (Blueprint $table) {
            $table->dropForeign(['session_id']);
            $table->dropForeign(['program_id']);
            $table->dropForeign(['level_id']);
            $table->dropColumn(['category', 'session_id', 'program_id', 'level_id', 'student_type', 'is_mandatory', 'allow_installments', 'default_due_date']);
            $table->unique(['name']);
        });
    }
};
