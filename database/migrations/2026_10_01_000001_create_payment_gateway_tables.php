<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payment routing (proposal, 2026-09-29) §1 — a gateway is now a DB row
 * with its own encrypted credentials, not a singleton-per-provider name
 * backed by a global Settings group. Several rows can share one
 * `provider` (e.g. two Credo rows, one per environment or merchant).
 * Column widths match this codebase's actual convention (increments/
 * unsignedInteger) rather than the proposal's generic bigint sketch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->increments('id');
            $table->string('provider', 40);
            $table->string('display_name', 120);
            $table->enum('environment', ['LIVE', 'TEST'])->default('LIVE');
            $table->boolean('is_enabled')->default(true);
            $table->enum('health_status', ['OK', 'FAILED', 'UNKNOWN'])->default('UNKNOWN');
            $table->dateTime('health_checked_at')->nullable();
            $table->string('health_message', 255)->nullable();
            $table->smallInteger('consecutive_ok')->unsigned()->default(0);
            $table->smallInteger('consecutive_failed')->unsigned()->default(0);
            $table->boolean('migrated_from_settings')->default(false);
            $table->unsignedInteger('created_by')->nullable();
            $table->unsignedInteger('updated_by')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->softDeletes();

            $table->index('provider');
            $table->index('is_enabled');
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('updated_by')->references('id')->on('users')->nullOnDelete();
        });

        Schema::create('gateway_credentials', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('gateway_id');
            $table->string('field', 60);
            $table->boolean('is_secret');
            $table->text('value')->nullable();
            $table->text('value_encrypted')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('gateway_id')->references('id')->on('payment_gateways')->cascadeOnDelete();
            $table->unique(['gateway_id', 'field']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gateway_credentials');
        Schema::dropIfExists('payment_gateways');
    }
};
