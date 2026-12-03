<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** C5 — audited normalization records that sit on top of the Moodle-derived raw score. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grade_adjustment_batches', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_offering_id');
            $table->enum('type', ['ADD_MARKS', 'SET_MISSING']);
            $table->enum('component', ['CA', 'EXAM']);
            $table->decimal('value', 5, 2);
            $table->enum('target', ['ALL', 'BELOW_TOTAL', 'SELECTED', 'MISSING_ONLY']);
            $table->json('target_params')->nullable();
            $table->text('reason');
            $table->enum('status', ['PENDING_APPROVAL', 'APPLIED', 'REJECTED', 'REVERTED']);
            $table->unsignedInteger('created_by');
            $table->string('creator_role', 30);
            $table->unsignedInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users');
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
            $table->index(['course_offering_id', 'status']);
        });

        Schema::create('grade_adjustments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('grade_id');
            $table->unsignedInteger('batch_id')->nullable();
            $table->enum('type', ['ADD_MARKS', 'SET_MISSING', 'ADD', 'SET']);
            $table->enum('component', ['CA', 'EXAM']);
            $table->decimal('value', 5, 2);
            $table->decimal('applied_delta', 6, 2)->default(0);
            $table->decimal('before_value', 6, 2)->nullable();
            $table->decimal('after_value', 6, 2)->nullable();
            $table->boolean('capped')->default(false);
            $table->text('reason');
            $table->enum('status', ['PENDING_APPROVAL', 'APPLIED', 'REJECTED', 'REVERTED', 'SUPERSEDED']);
            $table->unsignedInteger('created_by');
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('grade_id')->references('id')->on('grades')->cascadeOnDelete();
            $table->foreign('batch_id')->references('id')->on('grade_adjustment_batches')->cascadeOnDelete();
            $table->foreign('created_by')->references('id')->on('users');
            $table->index(['grade_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grade_adjustments');
        Schema::dropIfExists('grade_adjustment_batches');
    }
};
