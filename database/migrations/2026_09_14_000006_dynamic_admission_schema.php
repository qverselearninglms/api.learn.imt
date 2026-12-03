<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Dynamic Admission — sandbox/dynamic-admission/ (README.md,
 * SCHEMA_CHANGES.md, API_CONTRACTS.md). Every process stage and every
 * form field becomes data: PROCESS rows get a `type` (fixed set) +
 * `config` (per-instance settings); FORM fields gain system-field
 * binding, conditional visibility, live option sources, and one level of
 * nesting. Additive throughout — every new column is nullable/defaulted,
 * every new table is new.
 *
 * Doctrine DBAL isn't installed (established earlier this session), so
 * the new enum values on admission_form_fields.type use a raw MODIFY
 * rather than Schema::table()->change().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_step_definitions', function (Blueprint $table) {
            // PROCESS rows only; null for FORM (which has no "type" of its
            // own — its rows are all just form pages). Nullable rather
            // than a NOT NULL with a default, since a null `type` on a
            // PROCESS row would be a real data problem worth being able
            // to detect, not something a default value should hide.
            $table->string('stage_type', 30)->nullable()->after('program_id');
            $table->json('config')->nullable()->after('stage_type');
        });

        DB::statement("
            ALTER TABLE admission_form_fields
            MODIFY type ENUM('TEXT','TEXTAREA','EMAIL','PHONE','NUMBER','DATE','SELECT','MULTISELECT','FILE','REPEATING_GROUP','BOOLEAN','RADIO','YEAR') NOT NULL
        ");

        Schema::table('admission_form_fields', function (Blueprint $table) {
            $table->boolean('is_active')->default(true)->after('repeatable');
            // Binds this field to a real Application column (e.g. "dob",
            // "stateOfOrigin") — README §2A. Unique per the whole table,
            // not per-step: a system field is seeded onto exactly one
            // step and stays there.
            $table->string('system_key', 100)->nullable()->unique()->after('is_active');
            $table->boolean('locked_required')->default(false)->after('system_key');
            $table->string('placeholder', 200)->nullable()->after('locked_required');
            $table->string('width', 10)->default('FULL')->after('placeholder');
            $table->json('default_value')->nullable()->after('width');
            $table->json('visible_when')->nullable()->after('default_value');
            $table->string('options_source', 20)->nullable()->after('visible_when');
            $table->string('depends_on', 100)->nullable()->after('options_source');
            $table->unsignedInteger('parent_field_id')->nullable()->after('depends_on');

            $table->foreign('parent_field_id')->references('id')->on('admission_form_fields')->cascadeOnDelete();
            $table->index('parent_field_id');
        });

        Schema::create('admission_stage_progress', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('session_id');
            $table->unsignedInteger('step_id');
            $table->string('stage_key', 60);
            $table->enum('status', ['NOT_STARTED', 'IN_PROGRESS', 'COMPLETED', 'BLOCKED'])->default('NOT_STARTED');
            // CONTENT: {acknowledgedAt}. DOCUMENT_UPLOAD: {documents: [{key, documentId}]}.
            // PROGRAM_CHOICE/PAYMENT/FORM/DECISION need no stored state —
            // their status is derived on read from existing records
            // (README §5's own "no duplication" rule) and this table is
            // never written for them.
            $table->json('data')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('session_id')->references('id')->on('academic_sessions')->cascadeOnDelete();
            $table->foreign('step_id')->references('id')->on('admission_step_definitions')->cascadeOnDelete();
            $table->unique(['user_id', 'session_id', 'stage_key']);
        });

        Schema::table('admission_applications', function (Blueprint $table) {
            // {[stepKey]: {[fieldKey]: value}} — unbound (no systemKey)
            // field answers only; bound answers land on their real
            // column, same as custom_fields did (kept, not replaced —
            // README §5's migration note: old reads must keep working).
            $table->json('answers')->nullable()->after('custom_fields');
            // The resolved FORM steps + fields at submission time, so a
            // later admin edit to the field definitions never changes how
            // an already-submitted application is displayed.
            $table->json('form_snapshot')->nullable()->after('answers');
            $table->unsignedInteger('form_version')->default(1)->after('form_snapshot');
        });
    }

    public function down(): void
    {
        Schema::table('admission_applications', function (Blueprint $table) {
            $table->dropColumn(['answers', 'form_snapshot', 'form_version']);
        });

        Schema::dropIfExists('admission_stage_progress');

        Schema::table('admission_form_fields', function (Blueprint $table) {
            $table->dropForeign(['parent_field_id']);
            $table->dropColumn([
                'is_active', 'system_key', 'locked_required', 'placeholder', 'width',
                'default_value', 'visible_when', 'options_source', 'depends_on', 'parent_field_id',
            ]);
        });

        DB::statement("
            ALTER TABLE admission_form_fields
            MODIFY type ENUM('TEXT','TEXTAREA','EMAIL','PHONE','NUMBER','DATE','SELECT','MULTISELECT','FILE','REPEATING_GROUP') NOT NULL
        ");

        Schema::table('admission_step_definitions', function (Blueprint $table) {
            $table->dropColumn(['stage_type', 'config']);
        });
    }
};
