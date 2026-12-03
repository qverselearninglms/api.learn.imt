<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old portal's reg number (2026-11-26). Students converted after the
 * migration get a new matric number in the portal's format; the reg number
 * the old portal gave them is kept here. Filled from the old portal
 * automatically (legacy:fill-old-reg-numbers, Old portal reconcile).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('students', 'old_reg_number')) {
            Schema::table('students', function (Blueprint $table) {
                $table->string('old_reg_number', 100)->nullable()->after('matric_number');
                $table->index('old_reg_number');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('students', 'old_reg_number')) {
            Schema::table('students', function (Blueprint $table) {
                $table->dropIndex(['old_reg_number']);
                $table->dropColumn('old_reg_number');
            });
        }
    }
};
