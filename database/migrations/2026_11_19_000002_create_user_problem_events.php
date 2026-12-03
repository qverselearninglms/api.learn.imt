<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Student problems (2026-11-19): every request a student or applicant made
 * that failed (form rejected, payment error, server error, sign-in failed),
 * so admins see who is stuck and can escalate it to the super admin.
 * Repeats of the same failure within 30 minutes are one row (occurrences).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_problem_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id')->nullable();
            $table->string('email', 255)->nullable();
            $table->string('role', 30)->nullable();
            $table->string('action', 120);                  // "Submitting the application form"
            $table->string('method', 10);
            $table->string('path', 255);
            $table->unsignedSmallInteger('status');
            $table->string('message', 500)->nullable();
            $table->json('errors')->nullable();             // field => first message
            $table->string('ip', 45)->nullable();
            $table->unsignedInteger('occurrences')->default(1);
            $table->dateTime('last_seen_at');
            $table->string('state', 12)->default('OPEN');  // OPEN | ESCALATED | RESOLVED
            $table->text('escalation_note')->nullable();
            $table->unsignedInteger('escalated_by')->nullable();
            $table->dateTime('escalated_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->unsignedInteger('resolved_by')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->index(['state', 'last_seen_at']);
            $table->index(['user_id', 'last_seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_problem_events');
    }
};
