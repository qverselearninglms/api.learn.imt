<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Insights & personalisation (2026-12-14): usage events, a profile per user,
 * explainable predictions with their inputs, training snapshots that get
 * outcome labels later (so models improve from real results), model versions
 * with their accuracy, human follow-ups and feedback, and one settings row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('insight_events', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id');
            $table->string('role', 30)->nullable();
            $table->string('type', 20);            // PAGE_VIEW, CLICK, SEARCH, ACTION, ERROR
            $table->string('name', 160);           // path or action name, never a query string
            $table->unsignedInteger('course_offering_id')->nullable();
            $table->json('meta')->nullable();
            $table->string('session_key', 40)->nullable();
            $table->dateTime('created_at');
            $table->index(['user_id', 'created_at']);
            $table->index(['type', 'created_at']);
            $table->index(['role', 'created_at']);
        });

        Schema::create('insight_profiles', function (Blueprint $table) {
            $table->unsignedInteger('user_id')->primary();
            $table->string('role', 30)->nullable();
            $table->json('features');
            $table->text('summary')->nullable();   // the short text the AI may see
            $table->boolean('personalization_enabled')->default(true);
            $table->dateTime('computed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('insight_predictions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('user_id');
            $table->string('kind', 30);            // COURSE_RISK, DISENGAGEMENT, FEE_RISK
            $table->unsignedInteger('subject_id')->default(0); // course offering for COURSE_RISK, else 0
            $table->decimal('score', 5, 4);
            $table->string('level', 10);           // LOW, MEDIUM, HIGH
            $table->json('reasons');
            $table->json('features');
            $table->string('model_version', 40);
            $table->dateTime('computed_at');
            $table->unique(['user_id', 'kind', 'subject_id']);
            $table->index(['kind', 'level']);
        });

        Schema::create('insight_training_rows', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('kind', 30);
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('subject_id')->default(0);
            $table->json('features');
            $table->boolean('label')->nullable();  // filled in once the real outcome is known
            $table->date('snapshot_on');
            $table->dateTime('labelled_at')->nullable();
            $table->unique(['kind', 'user_id', 'subject_id', 'snapshot_on'], 'insight_rows_unique');
            $table->index(['kind', 'label']);
        });

        Schema::create('insight_models', function (Blueprint $table) {
            $table->increments('id');
            $table->string('kind', 30);
            $table->string('version', 40);
            $table->json('weights');
            $table->json('metrics')->nullable();
            $table->string('status', 12);          // ACTIVE, RETIRED, REJECTED
            $table->string('source', 12);          // DEFAULT (expert weights) or TRAINED
            $table->dateTime('trained_at');
            $table->index(['kind', 'status']);
        });

        Schema::create('insight_actions', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('actor_id');
            $table->unsignedInteger('user_id');    // whom it is about
            $table->unsignedBigInteger('prediction_id')->nullable();
            $table->string('target', 60)->nullable(); // recommendation key for feedback
            $table->string('action', 20);          // CONTACTED, DISMISSED, HELPFUL, NOT_HELPFUL, OPENED
            $table->string('note', 500)->nullable();
            $table->dateTime('created_at');
            $table->index(['action', 'created_at']);
            $table->index('user_id');
        });

        Schema::create('insight_settings', function (Blueprint $table) {
            $table->increments('id');
            $table->boolean('tracking_enabled')->default(true);
            $table->boolean('predictions_enabled')->default(true);
            $table->boolean('ai_personalization_enabled')->default(true);
            $table->boolean('auto_learning_enabled')->default(true);
            $table->unsignedSmallInteger('event_retention_days')->default(365);
            $table->unsignedSmallInteger('min_training_rows')->default(200);
            $table->dateTime('last_run_at')->nullable();
            $table->json('last_run_summary')->nullable();
            $table->timestamps();
        });
        DB::table('insight_settings')->insert(['created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        foreach (['insight_settings', 'insight_actions', 'insight_models', 'insight_training_rows', 'insight_predictions', 'insight_profiles', 'insight_events'] as $t) Schema::dropIfExists($t);
    }
};
