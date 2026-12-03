<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Multi-Program Platform, §D — a university running Foundational/Part-Time
 * intakes alongside Degree needs those as real ProgramCategory values, not
 * squeezed into an existing one. Additive only; every existing program row
 * keeps its current category unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE programs MODIFY program_category ENUM('DEGREE', 'POSTGRADUATE', 'CERTIFICATE', 'DIPLOMA', 'SECONDARY_SCHOOL', 'FOUNDATIONAL', 'PART_TIME') NOT NULL DEFAULT 'DEGREE'");
    }

    public function down(): void
    {
        DB::table('programs')->whereIn('program_category', ['FOUNDATIONAL', 'PART_TIME'])->update(['program_category' => 'DEGREE']);
        DB::statement("ALTER TABLE programs MODIFY program_category ENUM('DEGREE', 'POSTGRADUATE', 'CERTIFICATE', 'DIPLOMA', 'SECONDARY_SCHOOL') NOT NULL DEFAULT 'DEGREE'");
    }
};
