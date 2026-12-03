<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Real values in the old ODL database did not fit (legacy preflight
 * DATA_TOO_LONG, 2026-11-11): exam sitting types up to 15 characters
 * ("WAEC (Private)") in a 10-character column, and phone numbers up to 23
 * characters in 20-character columns. Widened so nothing is cut short.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_applications', function (Blueprint $table) {
            $table->string('first_sitting_type', 30)->nullable()->change();
            $table->string('second_sitting_type', 30)->nullable()->change();
            $table->string('phone_number', 30)->change();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_number', 30)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Not narrowed back: that would cut imported values.
    }
};
