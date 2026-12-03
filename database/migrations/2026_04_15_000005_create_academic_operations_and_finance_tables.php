<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_enrollments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('offering_id');
            $table->unsignedInteger('semester_id');
            $table->enum('status', ['ENROLLED', 'DROPPED', 'WITHDRAWN'])->default('ENROLLED');
            $table->dateTime('enrolled_at')->useCurrent();
            $table->dateTime('dropped_at')->nullable();
            $this->auditColumns($table);

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreign('semester_id')->references('id')->on('semesters');
            $table->unique(['student_id', 'offering_id']);
            $table->index('student_id');
            $table->index('offering_id');
            $table->index('semester_id');
        });

        Schema::create('grades', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('course_id');
            $table->unsignedInteger('semester_id');
            $table->decimal('ca_score', 5, 2)->nullable();
            $table->decimal('exam_score', 5, 2)->nullable();
            $table->decimal('total_score', 5, 2)->nullable();
            $table->unsignedInteger('grade_scale_id')->nullable();
            $table->decimal('grade_point', 3, 2)->nullable();
            $table->enum('status', ['DRAFT', 'SUBMITTED', 'APPROVED', 'PUBLISHED'])->default('DRAFT');
            $table->unsignedInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->string('remarks', 255)->nullable();
            $this->auditColumns($table);

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('semester_id')->references('id')->on('semesters');
            $table->foreign('grade_scale_id')->references('id')->on('grade_scales');
            $table->unique(['student_id', 'course_id', 'semester_id']);
            $table->index('student_id');
            $table->index('course_id');
            $table->index('semester_id');
            $table->index('grade_scale_id');
        });

        Schema::create('cgpa_history', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('semester_id');
            $table->decimal('gpa', 3, 2);
            $table->decimal('cgpa', 3, 2);
            $table->integer('total_credit_units');
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('semester_id')->references('id')->on('semesters');
            $table->unique(['student_id', 'semester_id']);
            $table->index('student_id');
            $table->index('semester_id');
        });

        Schema::create('fee_types', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100)->unique();
            $table->text('description')->nullable();
            $table->decimal('amount', 12, 2);
            $table->boolean('is_recurring')->default(false);
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('student_id')->nullable();
            $table->string('invoice_number', 30)->unique();
            $table->unsignedInteger('fee_type_id');
            $table->decimal('amount', 12, 2);
            $table->dateTime('due_date');
            $table->enum('status', ['PENDING', 'PARTIALLY_PAID', 'PAID', 'OVERDUE', 'CANCELLED'])->default('PENDING');
            $table->unsignedInteger('issued_by');
            $this->auditColumns($table);

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('fee_type_id')->references('id')->on('fee_types');
            $table->index('user_id');
            $table->index('student_id');
            $table->index('fee_type_id');
            $table->index('issued_by');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('invoice_id');
            $table->decimal('amount', 12, 2);
            $table->enum('method', ['BANK_TRANSFER', 'CARD', 'USSD', 'GATEWAY']);
            $table->string('reference_number', 50)->unique();
            $table->enum('status', ['PENDING', 'COMPLETED', 'FAILED', 'REFUNDED'])->default('PENDING');
            $table->dateTime('paid_at')->useCurrent();
            $table->dateTime('verified_at')->nullable();
            $this->auditColumns($table);

            $table->foreign('invoice_id')->references('id')->on('invoices')->cascadeOnDelete();
            $table->index('invoice_id');
        });

        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('payment_id');
            $table->string('transaction_ref', 100)->unique();
            $table->decimal('amount', 12, 2);
            $table->string('status', 20);
            $table->text('gateway_response')->nullable();
            $table->dateTime('processed_at')->useCurrent();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('payment_id')->references('id')->on('payments')->cascadeOnDelete();
            $table->index('payment_id');
        });

        Schema::create('hostels', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100)->unique();
            $table->string('hostel_type', 10);
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);
        });

        Schema::create('hostel_blocks', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('hostel_id');
            $table->string('name', 50);
            $table->integer('floors');
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('hostel_id')->references('id')->on('hostels')->cascadeOnDelete();
            $table->unique(['hostel_id', 'name']);
            $table->index('hostel_id');
        });

        Schema::create('hostel_rooms', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('block_id');
            $table->string('room_number', 10);
            $table->integer('floor');
            $table->integer('capacity');
            $table->string('room_type', 20);
            $table->boolean('is_available')->default(true);
            $this->auditColumns($table);

            $table->foreign('block_id')->references('id')->on('hostel_blocks')->cascadeOnDelete();
            $table->unique(['block_id', 'room_number']);
            $table->index('block_id');
        });

        Schema::create('hostel_allocations', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('room_id');
            $table->unsignedInteger('session_id');
            $table->string('status', 20)->default('active');
            $table->dateTime('allocated_at')->useCurrent();
            $table->dateTime('vacated_at')->nullable();
            $this->auditColumns($table);

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('room_id')->references('id')->on('hostel_rooms')->cascadeOnDelete();
            $table->index('student_id');
            $table->index('room_id');
            $table->index('session_id');
        });

        Schema::create('student_documents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->string('document_type', 30);
            $table->string('file_name', 255);
            $table->string('file_path');
            $table->integer('file_size');
            $table->string('mime_type', 100);
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('verified_by')->nullable();
            $table->dateTime('verified_at')->nullable();
            $table->dateTime('uploaded_at')->useCurrent();
            $this->auditColumns($table);

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->index('student_id');
            $table->index('document_type');
        });

        Schema::create('clearance_types', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 50)->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);
        });

        Schema::create('student_clearances', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('student_id');
            $table->unsignedInteger('clearance_type_id');
            $table->enum('status', ['PENDING', 'APPROVED', 'REJECTED'])->default('PENDING');
            $table->unsignedInteger('approver_id')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->text('comments')->nullable();
            $table->dateTime('requested_at')->useCurrent();
            $this->auditColumns($table);

            $table->foreign('student_id')->references('id')->on('students')->cascadeOnDelete();
            $table->foreign('clearance_type_id')->references('id')->on('clearance_types');
            $table->unique(['student_id', 'clearance_type_id']);
            $table->index('student_id');
            $table->index('clearance_type_id');
            $table->index('approver_id');
        });

        Schema::create('notification_templates', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 50)->unique();
            $table->string('subject', 200);
            $table->text('body');
            $table->enum('channel', ['EMAIL', 'SMS', 'IN_APP', 'PUSH']);
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('template_id')->nullable();
            $table->string('subject', 200);
            $table->text('body');
            $table->enum('channel', ['EMAIL', 'SMS', 'IN_APP', 'PUSH']);
            $table->enum('status', ['PENDING', 'SENT', 'FAILED', 'READ'])->default('PENDING');
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('read_at')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('template_id')->references('id')->on('notification_templates');
            $table->index('user_id');
            $table->index('template_id');
            $table->index('status');
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('user_id');
            $table->string('action', 50);
            $table->string('entity_type', 50);
            $table->unsignedInteger('entity_id');
            $table->text('old_values')->nullable();
            $table->text('new_values')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->dateTime('created_at')->useCurrent();

            $table->foreign('user_id')->references('id')->on('users');
            $table->index('user_id');
            $table->index(['entity_type', 'entity_id']);
            $table->index('created_at');
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->increments('id');
            $table->string('title', 200);
            $table->longText('content');
            $table->string('category', 30);
            $table->string('priority', 10)->default('normal');
            $table->unsignedInteger('published_by');
            $table->dateTime('published_at')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->boolean('is_published')->default(false);
            $this->auditColumns($table);

            $table->index('category');
            $table->index('published_by');
            $table->index('published_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('announcements');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('notification_templates');
        Schema::dropIfExists('student_clearances');
        Schema::dropIfExists('clearance_types');
        Schema::dropIfExists('student_documents');
        Schema::dropIfExists('hostel_allocations');
        Schema::dropIfExists('hostel_rooms');
        Schema::dropIfExists('hostel_blocks');
        Schema::dropIfExists('hostels');
        Schema::dropIfExists('payment_transactions');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('fee_types');
        Schema::dropIfExists('cgpa_history');
        Schema::dropIfExists('grades');
        Schema::dropIfExists('student_enrollments');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
