<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bursary's decisions on old-portal receipts the matching could not settle
 * on its own (2026-11-19): credit a chosen person, add a receipt Credo
 * confirms although the fee looks paid, or hold one that was undone.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legacy_payment_log_decisions')) {
            return;
        }
        Schema::create('legacy_payment_log_decisions', function (Blueprint $table) {
            $table->increments('id');
            $table->string('reference_key', 255)->unique();   // lower-cased Credo reference
            $table->string('action', 20);                     // PERSON | ADD_ANYWAY | HOLD
            $table->unsignedInteger('user_id')->nullable();   // PERSON: who is credited
            $table->string('note', 400)->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            $table->foreign('created_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_payment_log_decisions');
    }
};
