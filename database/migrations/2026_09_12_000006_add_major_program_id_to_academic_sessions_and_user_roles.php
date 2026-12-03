<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Major-Program Scoping, SCHEMA_CHANGES.md §2/§3.
 *
 * academic_sessions.major_program_id: null = institution-wide shared
 * session, today's exact behavior. The original design doc's "one active
 * session" constraint is written as a Postgres partial unique index
 * (`CREATE UNIQUE INDEX ... WHERE is_active = true`), which MySQL doesn't
 * support at all (no partial/filtered indexes). This codebase never
 * enforced that rule at the DB layer to begin with though — it's pure
 * application logic in AcademicService::activateSession() (deactivate
 * every other row, then activate this one) — so there's no MySQL-index
 * gap to work around: AcademicService is being updated in this same
 * change-set to scope that deactivation by major_program_id instead of
 * doing it globally, which reproduces "one active session per major
 * program" without needing any DB constraint at all.
 *
 * user_roles.major_program_id: null = unscoped grant (SUPER_ADMIN's
 * permanent state; also fine for any role an admin deliberately leaves
 * institution-wide). Widens the unique constraint from (user_id, role_id)
 * to (user_id, role_id, major_program_id) so the same user can hold the
 * same role scoped to two different major programs as two separate rows
 * (e.g. a TUTOR teaching in both Degree and Part-Time programmes).
 *
 * Schema only — see the README's own §6 rollout order and this project's
 * accompanying implementation notes: query-level scope ENFORCEMENT across
 * every program-scoped list endpoint is explicitly deferred, matching the
 * design doc's own "budget this as its own project" framing for §C/D. This
 * migration only adds the nullable column + widened uniqueness so nothing
 * currently scoped becomes unintentionally restricted; existing rows keep
 * major_program_id = null, which is unscoped/sees-everything today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->dropUnique(['name']);
        });
        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            // Was a bare unique(name) — widened so two different major
            // programs can each run their own "2026/2027" session without
            // colliding (e.g. Degree and Part-Time programmes on
            // independent calendars that happen to use the same label).
            $table->unique(['name', 'major_program_id'], 'academic_sessions_name_major_program_unique');
            $table->index('major_program_id');
        });

        Schema::table('user_roles', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'role_id']);
        });
        Schema::table('user_roles', function (Blueprint $table) {
            $table->unsignedInteger('major_program_id')->nullable()->after('role_id');
            $table->foreign('major_program_id')->references('id')->on('major_programs')->nullOnDelete();
            $table->unique(['user_id', 'role_id', 'major_program_id'], 'user_roles_user_role_scope_unique');
            $table->index('major_program_id');
        });
    }

    public function down(): void
    {
        Schema::table('user_roles', function (Blueprint $table) {
            $table->dropUnique('user_roles_user_role_scope_unique');
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
        Schema::table('user_roles', function (Blueprint $table) {
            $table->unique(['user_id', 'role_id']);
        });

        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->dropUnique('academic_sessions_name_major_program_unique');
            $table->dropForeign(['major_program_id']);
            $table->dropColumn('major_program_id');
        });
        Schema::table('academic_sessions', function (Blueprint $table) {
            $table->unique('name');
        });
    }
};
