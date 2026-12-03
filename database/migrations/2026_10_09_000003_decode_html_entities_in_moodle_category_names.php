<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Found live 2026-10-09: category names pulled before MoodleApiClient::
 * getCategories() decoded them were stored HTML-escaped
 * ("SCHOOL OF BUSINESS &amp; MANAGEMENT STUDIES"). Decodes them in place, in
 * the mapping rows (name + the error text that quotes it) and the academic
 * units created from them. Only rows containing an entity are touched.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'moodle_sync_categories' => ['moodle_category_name', 'sync_error'],
        'academic_units' => ['name'],
        'faculties' => ['name'],
        'departments' => ['name'],
        'programs' => ['name'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::table($table)->where($column, 'like', '%&%;%')->orderBy('id')->each(function ($row) use ($table, $column) {
                    $decoded = html_entity_decode($row->{$column}, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                    if ($decoded !== $row->{$column}) {
                        DB::table($table)->where('id', $row->id)->update([$column => $decoded]);
                    }
                });
            }
        }
    }

    public function down(): void
    {
        // Not reversible: the escaped form was never what Moodle displays.
    }
};
