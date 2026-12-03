<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Production 2026-11-19: application submit failed with a 500 —
 * "Field 'next_of_kin_name' doesn't have a default value". These columns
 * are filled from the admission form, and which questions a form asks is
 * set per major program by the admins. A form without (say) the Next of Kin
 * step left them empty, and MySQL refused the row. They hold whatever the
 * form collected, so they may be empty.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'date_of_birth' => 'DATETIME',
        'gender' => "ENUM('MALE','FEMALE')",
        'state_of_origin' => 'VARCHAR(50)',
        'lga_of_origin' => 'VARCHAR(100)',
        'religion' => 'VARCHAR(30)',
        'hometown' => 'VARCHAR(100)',
        'hometown_address' => 'TEXT',
        'contact_address' => 'TEXT',
        'next_of_kin_name' => 'VARCHAR(200)',
        'next_of_kin_relationship' => 'VARCHAR(30)',
        'next_of_kin_phone_number' => 'VARCHAR(20)',
        'next_of_kin_address' => 'TEXT',
    ];

    public function up(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        $parts = [];
        foreach (self::COLUMNS as $column => $type) {
            $parts[] = "MODIFY `$column` $type NULL";
        }
        DB::statement('ALTER TABLE `admission_applications` ' . implode(', ', $parts));
    }

    public function down(): void
    {
        // Rows saved without these answers would block a NOT NULL change.
    }
};
