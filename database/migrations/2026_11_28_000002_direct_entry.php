<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Direct entry (2026-11-28).
 *
 *  - programs.direct_entry_level_id: the level direct-entry students start at
 *    (200 by default, 300 for some programmes); null = no direct entry.
 *    Every programme starts at 200 level when that level exists.
 *  - admission_program_choices: an admin checks a direct-entry or transfer
 *    applicant's qualification before they may pay the acceptance fee
 *    (entry_verification_status APPROVED / REJECTED; null = not checked yet)
 *    and, for a transfer, picks the level (entry_level_id).
 *  - students.entry_level_id: the level the student started at; direct-entry
 *    students skip the departmental courses below it.
 *
 * Nullable columns only, plus the 200-level default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('programs', function (Blueprint $table) {
            $table->unsignedInteger('direct_entry_level_id')->nullable()->after('entry_level_id');
            $table->foreign('direct_entry_level_id')->references('id')->on('levels')->nullOnDelete();
        });

        Schema::table('admission_program_choices', function (Blueprint $table) {
            $table->string('entry_verification_status', 10)->nullable()->after('study_mode');
            $table->unsignedInteger('entry_level_id')->nullable()->after('entry_verification_status');
            $table->text('entry_verification_note')->nullable()->after('entry_level_id');
            $table->unsignedInteger('entry_verified_by')->nullable()->after('entry_verification_note');
            $table->dateTime('entry_verified_at')->nullable()->after('entry_verified_by');
            $table->foreign('entry_level_id')->references('id')->on('levels')->nullOnDelete();
        });

        Schema::table('students', function (Blueprint $table) {
            $table->unsignedInteger('entry_level_id')->nullable()->after('current_level_id');
            $table->foreign('entry_level_id')->references('id')->on('levels')->nullOnDelete();
        });

        $level200 = DB::table('levels')->where('numeric_value', 200)->value('id');
        if ($level200 !== null) {
            DB::table('programs')->whereNull('direct_entry_level_id')->update(['direct_entry_level_id' => $level200]);
        }
    }

    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropForeign(['entry_level_id']);
            $table->dropColumn('entry_level_id');
        });
        Schema::table('admission_program_choices', function (Blueprint $table) {
            $table->dropForeign(['entry_level_id']);
            $table->dropColumn(['entry_verification_status', 'entry_level_id', 'entry_verification_note', 'entry_verified_by', 'entry_verified_at']);
        });
        Schema::table('programs', function (Blueprint $table) {
            $table->dropForeign(['direct_entry_level_id']);
            $table->dropColumn('direct_entry_level_id');
        });
    }
};
