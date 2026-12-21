<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_student_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedInteger('course_offering_id');
            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('ai_messages')->nullOnDelete();
            $table->string('title');
            $table->longText('content');
            $table->timestamps();
            $table->index(['user_id', 'course_offering_id']);
        });

        Schema::create('ai_practice_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('question_set_id')->constrained('ai_question_sets')->cascadeOnDelete();
            $table->unsignedInteger('user_id');
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('score')->default(0);
            $table->unsignedSmallInteger('total')->default(0);
            $table->json('answers');
            $table->timestamps();
            $table->index(['user_id', 'question_set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_practice_attempts');
        Schema::dropIfExists('ai_student_notes');
    }
};
