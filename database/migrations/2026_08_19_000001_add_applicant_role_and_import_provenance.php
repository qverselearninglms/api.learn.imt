<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two changes, both on explicit user instruction:
 *
 * 1. Registration now assigns the `applicant` role instead of `student`
 *    (RoleSeeder adds the row; no schema change needed for that part —
 *    roles are just rows in the existing `roles` table).
 *
 * 2. Bulk CSV/Excel import (superadmin/admin/hod) can create User +
 *    Student/Lecturer/Staff records directly, bypassing the normal
 *    register -> apply -> admit -> pay flow. `imported_at`/`imported_by`
 *    on `users`, and `imported_at` on the three profile tables, is the
 *    "insignia" that marks a record as import-created so the distinction
 *    from an organically-progressed record is never lost.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('users', 'imported_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dateTime('imported_at')->nullable()->after('last_login_at');
                $table->unsignedInteger('imported_by')->nullable()->after('imported_at');

                $table->foreign('imported_by')->references('id')->on('users')->nullOnDelete();
                $table->index('imported_at');
            });
        }

        foreach (['students', 'lecturers', 'staff'] as $table) {
            if (!Schema::hasColumn($table, 'imported_at')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dateTime('imported_at')->nullable();
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['students', 'lecturers', 'staff'] as $table) {
            if (Schema::hasColumn($table, 'imported_at')) {
                Schema::table($table, function (Blueprint $blueprint) {
                    $blueprint->dropColumn('imported_at');
                });
            }
        }

        if (Schema::hasColumn('users', 'imported_at')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropForeign(['imported_by']);
                $table->dropColumn(['imported_at', 'imported_by']);
            });
        }
    }
};
