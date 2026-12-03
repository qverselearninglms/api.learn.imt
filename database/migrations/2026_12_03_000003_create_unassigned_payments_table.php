<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unassigned payments (2026-12-03): money Credo confirms was received but
 * that no portal account can be matched to yet, held like a bursary
 * suspense entry. Once it is known whose it is, it is assigned: a normal
 * payment is recorded on that person's invoice and the row points to it.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('unassigned_payments')) {
            return;
        }

        Schema::create('unassigned_payments', function (Blueprint $table) {
            $table->increments('id');
            $table->string('gateway', 20)->default('credo');
            $table->string('transaction_ref', 100)->unique();
            $table->string('payment_ref', 100)->nullable();
            $table->decimal('amount', 12, 2);              // what the institution received (Credo "settled")
            $table->decimal('debited_amount', 12, 2)->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('method', 30)->nullable();
            $table->string('service_code', 40)->nullable();
            $table->string('payer_name', 200)->nullable();
            $table->string('payer_email', 255)->nullable();
            $table->string('payer_phone', 40)->nullable();
            $table->string('source', 30)->default('CREDO_EXPORT');
            $table->text('note')->nullable();
            // UNASSIGNED | ASSIGNED
            $table->string('status', 20)->default('UNASSIGNED');
            $table->unsignedInteger('assigned_user_id')->nullable();
            $table->unsignedInteger('assigned_payment_id')->nullable();
            $table->unsignedInteger('assigned_by')->nullable();
            $table->dateTime('assigned_at')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unassigned_payments');
    }
};
