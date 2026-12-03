<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Structure Portal restructure, README.md §2/§4. Lookup table of
 * AcademicUnit node types (FACULTY, DEPARTMENT, PROGRAM, LEVEL, SEMESTER,
 * plus institution-invented types like SECTION/STREAM/TERM for a
 * WAEC-style secondary school) — open-ended so a deployment can add its
 * own type without a schema change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('academic_unit_types', function (Blueprint $table) {
            $table->increments('id');
            $table->string('code', 30)->unique();
            $table->string('label', 100);
            $this->auditColumns($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('academic_unit_types');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
