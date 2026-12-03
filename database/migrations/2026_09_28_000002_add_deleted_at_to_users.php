<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Redefines DELETE /users/:id, on direct instruction: revoke login (email,
 * username, password, tokens) while keeping every other record the user has
 * (grades, payments, enrollments, roles, name) fully intact — no cascade,
 * no data loss. `deleted_at` is a plain marker column, not a SoftDeletes
 * trait — deleted users must stay fully visible everywhere except login,
 * so no global "hide from every query" scope is attached to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dateTime('deleted_at')->nullable()->after('is_verified');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('deleted_at');
        });
    }
};
