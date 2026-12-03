<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * demographics_workflow.md — a single admin-managed source of truth for
 * Country/State/LocalGovernment, replacing free-text nationality/state_of_
 * origin/lga inputs across the admission form and user profiles. isActive
 * lets an admin retire a stale/wrong entry without breaking historical
 * records that already reference it by id — delete is for removing an
 * entry that was never actually used (see the delete-guard in each
 * controller), not for retiring one that was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->increments('id');
            $table->string('name', 100)->unique();
            $table->string('code', 2)->nullable()->unique();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->index('is_active');
        });

        Schema::create('states', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('country_id');
            $table->string('name', 100);
            $table->string('code', 10)->nullable();
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('country_id')->references('id')->on('countries');
            $table->unique(['country_id', 'name']);
            $table->index('country_id');
            $table->index('is_active');
        });

        Schema::create('local_governments', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('state_id');
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $this->auditColumns($table);

            $table->foreign('state_id')->references('id')->on('states');
            $table->unique(['state_id', 'name']);
            $table->index('state_id');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('local_governments');
        Schema::dropIfExists('states');
        Schema::dropIfExists('countries');
    }

    private function auditColumns(Blueprint $table): void
    {
        $table->dateTime('created_at')->useCurrent();
        $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
    }
};
