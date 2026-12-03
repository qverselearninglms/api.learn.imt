<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-phase progression (2026-11-24): a target-session standing created by phase 1
 * ("open the next session") is provisional until the promotion run of the source
 * session confirms or corrects it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('student_session_standings', function (Blueprint $table) {
            $table->boolean('is_provisional')->default(false)->after('state');
            $table->unsignedInteger('provisional_source_standing_id')->nullable()->after('is_provisional');

            $table->foreign('provisional_source_standing_id')->references('id')->on('student_session_standings')->nullOnDelete();
            $table->index('is_provisional');
        });
    }

    public function down(): void
    {
        Schema::table('student_session_standings', function (Blueprint $table) {
            $table->dropForeign(['provisional_source_standing_id']);
            $table->dropIndex(['is_provisional']);
            $table->dropColumn(['is_provisional', 'provisional_source_standing_id']);
        });
    }
};
