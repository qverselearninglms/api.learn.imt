<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Program Platform §B — typed, admin-composed field definitions for
 * a FORM-group admission step, so a Certificate program's application form
 * can ask different questions from Degree's without a code change. Only
 * the fields that genuinely vary per program go through this + the
 * companion Application.custom_fields JSON bag (see the next migration) —
 * universal fields (name, email, DOB, documents, program choice) stay real
 * typed columns on admission_applications, unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admission_form_fields', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('admission_step_definition_id');
            $table->foreign('admission_step_definition_id')->references('id')->on('admission_step_definitions')->cascadeOnDelete();
            $table->string('key', 100);
            $table->string('label', 200);
            $table->enum('type', ['TEXT', 'TEXTAREA', 'EMAIL', 'PHONE', 'NUMBER', 'DATE', 'SELECT', 'MULTISELECT', 'FILE', 'REPEATING_GROUP']);
            $table->integer('order');
            $table->boolean('is_required')->default(false);
            $table->text('help_text')->nullable();
            $table->json('options')->nullable();
            $table->json('validation')->nullable();
            $table->boolean('repeatable')->default(false);
            $this->auditColumns($table);

            $table->unique(['admission_step_definition_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admission_form_fields');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
