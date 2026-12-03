<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tutor_onboarding_workflow.md §2-5. Two independent additions:
 *
 * 1. `users.must_reset_password` — forces a password change on first login
 *    for any account whose password was system-generated rather than
 *    admin-typed (bulk import with no password column, resend-invite).
 *    Checked on every login response and /auth/me, cleared by the new
 *    POST /auth/change-password.
 *
 * 2. `lecturers.onboarding_progress` — the in-app first-login checklist
 *    state (profileConfirmed/coursesConfirmed/firstAnnouncementPosted),
 *    persisted server-side so it survives across devices/browsers rather
 *    than being a client-only dismissal.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('must_reset_password')->default(false)->after('is_verified');
        });

        Schema::table('lecturers', function (Blueprint $table) {
            $table->json('onboarding_progress')->nullable()->after('bio');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('must_reset_password');
        });

        Schema::table('lecturers', function (Blueprint $table) {
            $table->dropColumn('onboarding_progress');
        });
    }
};
