<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People deleted on purpose (the DELETE action of the LMS users sheet,
 * 2026-11-13). The legacy migration never imports these emails again, so a
 * deletion sticks even when the old portal still has the person.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legacy_migration_exclusions')) {
            return;
        }
        Schema::create('legacy_migration_exclusions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('email', 255)->unique();
            $table->string('reason', 255);
            $table->unsignedInteger('portal_user_id')->nullable();
            $table->unsignedInteger('moodle_user_id')->nullable();
            $table->unsignedInteger('excluded_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_migration_exclusions');
    }
};
