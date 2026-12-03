<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Nigerian polytechnic structure — National Diploma (ND) and Higher
 * National Diploma (HND) are distinct program categories, not a generic
 * DIPLOMA. Additive only: DIPLOMA stays valid for legacy rows, and every
 * existing row keeps its current category. Must match
 * App\Models\Academic\Program::CATEGORIES.
 */
return new class extends Migration
{
    private const NEW = "'DEGREE', 'POSTGRADUATE', 'NATIONAL_DIPLOMA', 'HIGHER_NATIONAL_DIPLOMA', 'CERTIFICATE', 'DIPLOMA', 'SECONDARY_SCHOOL', 'FOUNDATIONAL', 'PART_TIME'";

    private const OLD = "'DEGREE', 'POSTGRADUATE', 'CERTIFICATE', 'DIPLOMA', 'SECONDARY_SCHOOL', 'FOUNDATIONAL', 'PART_TIME'";

    public function up(): void
    {
        DB::statement('ALTER TABLE programs MODIFY program_category ENUM(' . self::NEW . ") NOT NULL DEFAULT 'DEGREE'");
        DB::statement('ALTER TABLE admission_step_definitions MODIFY program_category ENUM(' . self::NEW . ') NULL');
    }

    public function down(): void
    {
        foreach (['programs', 'admission_step_definitions'] as $table) {
            DB::table($table)->whereIn('program_category', ['NATIONAL_DIPLOMA', 'HIGHER_NATIONAL_DIPLOMA'])->update(['program_category' => 'DIPLOMA']);
        }

        DB::statement('ALTER TABLE programs MODIFY program_category ENUM(' . self::OLD . ") NOT NULL DEFAULT 'DEGREE'");
        DB::statement('ALTER TABLE admission_step_definitions MODIFY program_category ENUM(' . self::OLD . ') NULL');
    }
};
