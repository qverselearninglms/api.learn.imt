<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * admission_README.md is explicit: "matricNumber is NOT assigned at admission
 * offer time. It is generated when the Student record is created after tuition
 * payment verification." The original migration made `matric_number` NOT NULL,
 * which made that impossible. Raw SQL because doctrine/dbal (needed for
 * Blueprint::change()) isn't installed and this environment has no network
 * access to add it.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE admissions MODIFY matric_number VARCHAR(30) NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE admissions MODIFY matric_number VARCHAR(30) NOT NULL');
    }
};
