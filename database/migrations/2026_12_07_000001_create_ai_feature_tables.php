<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/** Shared AI data foundation; content and usage metrics are kept in separate tables (2026-12-07). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_feature_settings', function (Blueprint $table) {
            $table->id();
            $table->string('feature', 32)->unique();
            $table->boolean('enabled')->default(false);
            $table->string('model')->default('claude-opus-5-5');
            $table->string('effort', 16)->default('medium');
            $table->unsignedInteger('max_output_tokens')->default(4000);
            $table->unsignedInteger('daily_user_limit')->default(20);
            $table->unsignedBigInteger('monthly_budget_usd_micros')->default(0);
            $table->unsignedTinyInteger('alert_threshold_pct')->default(80);
            $table->boolean('hard_stop')->default(true);
            $table->unsignedInteger('updated_by')->nullable();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
            $table->timestamps();
        });
        Schema::create('ai_global_settings', function (Blueprint $table) {
            $table->id();
            $table->boolean('kill_switch')->default(true);
            $table->decimal('usd_to_ngn_rate', 14, 4)->default(0);
            $table->unsignedSmallInteger('retention_days')->default(180);
            $table->json('allowed_roles')->nullable();
            $table->json('pilot_scope')->nullable();
            $table->timestamps();
        });
        Schema::create('ai_privacy_acceptances', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('user_id')->unique();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->timestamp('accepted_at');
        });
        Schema::create('ai_course_settings', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('course_offering_id')->unique();
            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->boolean('integrity_guard_enabled')->default(true); $table->timestamps();
        });
        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->string('feature', 32);
            $table->unsignedInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedInteger('course_offering_id')->nullable()->index();
            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->nullOnDelete();
            $table->unsignedBigInteger('material_id')->nullable();
            $table->string('title')->nullable();
            $table->string('status', 16)->default('OPEN')->index();
            $table->boolean('flagged')->default(false)->index();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();
            $table->index(['feature', 'user_id', 'updated_at']);
        });
        Schema::create('ai_requests', function (Blueprint $table) {
            $table->id();
            $table->string('feature', 32);
            $table->unsignedInteger('user_id')->nullable();
            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->string('role', 32)->nullable();
            $table->unsignedInteger('course_offering_id')->nullable();
            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->nullOnDelete();
            $table->foreignId('conversation_id')->nullable()->constrained('ai_conversations')->nullOnDelete();
            $table->unsignedBigInteger('job_id')->nullable();
            $table->string('model')->nullable();
            $table->string('effort', 16)->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->unsignedBigInteger('cost_usd_micros')->default(0);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('ttft_ms')->nullable();
            $table->string('status', 24)->index();
            $table->string('error_type', 64)->nullable();
            $table->string('refusal_category', 64)->nullable();
            $table->boolean('fallback_used')->default(false);
            $table->string('anthropic_request_id')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['feature', 'created_at']);
            $table->index(['user_id', 'created_at']);
        });
        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained('ai_conversations')->cascadeOnDelete();
            $table->string('role', 16);
            $table->longText('content');
            $table->json('citations')->nullable();
            $table->foreignId('request_id')->nullable()->constrained('ai_requests')->nullOnDelete();
            $table->string('feedback', 8)->nullable();
            $table->text('feedback_note')->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['conversation_id', 'created_at']);
        });
        Schema::create('ai_kb_articles', function (Blueprint $table) {
            $table->id(); $table->string('title'); $table->longText('body'); $table->json('tags')->nullable();
            $table->string('audience', 16)->default('STUDENT'); $table->boolean('is_published')->default(false);
            $table->unsignedInteger('updated_by')->nullable(); $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete(); $table->timestamps();
            $table->index(['is_published', 'audience']);
        });
        Schema::create('ai_documents', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('course_offering_id')->index(); $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete(); $table->string('source', 16);
            $table->string('moodle_module_id')->nullable(); $table->string('file_name'); $table->string('mime', 128)->nullable();
            $table->char('sha256', 64)->nullable()->index(); $table->unsignedInteger('pages')->nullable();
            $table->unsignedInteger('token_estimate')->default(0); $table->longText('text')->nullable();
            $table->string('status', 16)->default('QUEUED')->index(); $table->text('error')->nullable();
            $table->timestamp('ingested_at')->nullable(); $table->timestamps();
            $table->unique(['course_offering_id', 'source', 'moodle_module_id'], 'ai_document_source_unique');
        });
        Schema::create('ai_document_chunks', function (Blueprint $table) {
            $table->id(); $table->foreignId('document_id')->constrained('ai_documents')->cascadeOnDelete();
            $table->unsignedInteger('seq'); $table->string('heading')->nullable(); $table->unsignedInteger('page_from')->nullable();
            $table->unsignedInteger('page_to')->nullable(); $table->longText('text'); $table->unique(['document_id', 'seq']);
        });
        Schema::create('ai_recordings', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('course_offering_id')->index(); $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete(); $table->string('source', 32);
            $table->unsignedInteger('created_by'); $table->foreign('created_by')->references('id')->on('users')->cascadeOnDelete();
            $table->string('source_ref'); $table->string('title'); $table->unsignedInteger('duration_s')->nullable();
            $table->string('status', 20)->default('QUEUED')->index(); $table->text('error')->nullable();
            $table->string('stt_provider', 32)->nullable(); $table->unsignedBigInteger('stt_cost_usd_micros')->default(0);
            $table->timestamps();
        });
        Schema::create('ai_transcripts', function (Blueprint $table) {
            $table->id(); $table->foreignId('recording_id')->unique()->constrained('ai_recordings')->cascadeOnDelete();
            $table->json('segments'); $table->longText('text'); $table->string('language', 16)->nullable(); $table->timestamps();
        });
        Schema::create('ai_lecture_notes', function (Blueprint $table) {
            $table->id(); $table->foreignId('recording_id')->nullable()->constrained('ai_recordings')->cascadeOnDelete();
            $table->foreignId('document_id')->nullable()->constrained('ai_documents')->cascadeOnDelete();
            $table->longText('summary')->nullable(); $table->json('key_points')->nullable(); $table->json('definitions')->nullable();
            $table->longText('revision_notes')->nullable(); $table->json('faq')->nullable(); $table->string('status', 16)->default('DRAFT');
            $table->unsignedInteger('reviewed_by')->nullable(); $table->foreign('reviewed_by')->references('id')->on('users')->nullOnDelete(); $table->timestamp('published_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ai_question_sets', function (Blueprint $table) {
            $table->id(); $table->unsignedInteger('course_offering_id')->index(); $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->unsignedInteger('created_by'); $table->foreign('created_by')->references('id')->on('users')->cascadeOnDelete(); $table->json('source_document_ids');
            $table->json('settings'); $table->string('status', 24)->default('DRAFT')->index(); $table->timestamps();
        });
        Schema::create('ai_questions', function (Blueprint $table) {
            $table->id(); $table->foreignId('question_set_id')->constrained('ai_question_sets')->cascadeOnDelete();
            $table->string('type', 16); $table->text('stem'); $table->json('options')->nullable(); $table->longText('answer');
            $table->text('explanation')->nullable(); $table->string('difficulty', 16); $table->string('bloom_level', 16);
            $table->json('source_ref')->nullable(); $table->string('status', 16)->default('DRAFT'); $table->boolean('edited')->default(false);
            $table->timestamps();
        });
        Schema::create('ai_jobs', function (Blueprint $table) {
            $table->id(); $table->string('type', 32); $table->string('subject_type', 64); $table->unsignedBigInteger('subject_id');
            $table->string('status', 16)->default('QUEUED')->index(); $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('error')->nullable(); $table->timestamp('started_at')->nullable(); $table->timestamp('finished_at')->nullable();
            $table->unsignedBigInteger('cost_usd_micros')->default(0); $table->timestamps();
        });
        if (Schema::getConnection()->getDriverName() === 'mysql') {
            Schema::table('ai_document_chunks', fn (Blueprint $table) => $table->fullText(['heading', 'text'], 'ai_chunks_fulltext'));
        }
        foreach (['SUPPORT', 'STUDY', 'TRANSCRIPT', 'QUIZ_GEN'] as $feature) {
            DB::table('ai_feature_settings')->insert([
                'feature' => $feature, 'enabled' => false, 'model' => 'claude-opus-5-5',
                'effort' => $feature === 'SUPPORT' ? 'low' : ($feature === 'QUIZ_GEN' ? 'high' : 'medium'),
                'max_output_tokens' => $feature === 'SUPPORT' ? 4000 : ($feature === 'STUDY' ? 8000 : 16000),
                'daily_user_limit' => 20, 'monthly_budget_usd_micros' => 0,
                'alert_threshold_pct' => 80, 'hard_stop' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        DB::table('ai_global_settings')->insert(['kill_switch' => true, 'retention_days' => 180, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function down(): void
    {
        foreach (['ai_document_chunks', 'ai_documents', 'ai_lecture_notes', 'ai_transcripts', 'ai_recordings', 'ai_questions', 'ai_question_sets', 'ai_jobs', 'ai_messages', 'ai_requests', 'ai_conversations', 'ai_kb_articles', 'ai_course_settings', 'ai_privacy_acceptances', 'ai_global_settings', 'ai_feature_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
