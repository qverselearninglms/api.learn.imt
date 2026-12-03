<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §5. A named, pluggable
 * grading configuration a Program opts into via programs.grading_scheme_id
 * (nullable — null means "use the institution's default GPA scheme",
 * i.e. today's behavior, unchanged). CREDIT_WEIGHTED_GPA keeps the
 * existing CgpaHistory-based formula; SIMPLE_AVERAGE (WAEC's 9-point
 * scale) writes to the new term_result_summaries table instead;
 * PASS_FAIL needs no aggregate table beyond Grade.status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('grading_schemes', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100)->unique();
            $table->enum('scheme_type', ['CREDIT_WEIGHTED_GPA', 'SIMPLE_AVERAGE', 'PASS_FAIL']);
            $table->decimal('pass_mark', 5, 2)->nullable();
            $table->integer('ca_weight_percent')->nullable();
            $table->integer('exam_weight_percent')->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('grading_schemes');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
