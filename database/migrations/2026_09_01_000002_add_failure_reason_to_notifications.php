<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * tutor_onboarding_workflow.md §9 — bulk-import/resend-invite need to
 * surface a real per-row emailError, not a generic "delivery failed"
 * string. NotificationService::deliver() previously only logged the
 * caught exception's message, never persisted it — nothing to read back
 * after the fact. This is what makes that possible without changing
 * deliver()'s existing synchronous-attempt design.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->text('failure_reason')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('notifications', function (Blueprint $table) {
            $table->dropColumn('failure_reason');
        });
    }
};
