<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Moodle Sync Reconcile & Reset, SCHEMA_CHANGES.md §3. Holds a reconcile
 * preview so apply() runs exactly what the admin reviewed — never a fresh
 * re-diff at apply time, which could differ from what was shown. UUID
 * primary key (not auto-increment) per the design doc's own contract,
 * matching the response shape ("previewId":
 * "0b8f6f1e-3c1a-4a52-9f0e-2f7d6d9a1c44").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('moodle_sync_reconcile_previews', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('module', 20);
            $table->json('changes');
            $table->string('moodle_hash', 64);
            $table->unsignedInteger('created_by');
            $table->dateTime('expires_at');
            $table->dateTime('applied_at')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('created_by')->references('id')->on('users')->cascadeOnDelete();
            $table->index('module');
            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('moodle_sync_reconcile_previews');
    }
};
