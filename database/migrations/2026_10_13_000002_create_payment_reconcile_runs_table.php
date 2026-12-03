<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per payments:reconcile-pending run (2026-10-13): proof the
 * scheduler is running, what each run found, and the watermark the next run
 * starts from ("every payment touched since the last run").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_reconcile_runs', function (Blueprint $table) {
            $table->increments('id');
            $table->dateTime('started_at');
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('window_from');
            $table->enum('status', ['RUNNING', 'DONE', 'FAILED'])->default('RUNNING');
            $table->unsignedInteger('checked')->default(0);
            $table->unsignedInteger('changed')->default(0);
            $table->unsignedInteger('unchanged')->default(0);
            $table->unsignedInteger('discrepancies')->default(0);
            $table->unsignedInteger('errors')->default(0);
            $table->unsignedInteger('webhook_events_retried')->default(0);
            $table->text('error')->nullable();
            $table->index(['status', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_reconcile_runs');
    }
};
