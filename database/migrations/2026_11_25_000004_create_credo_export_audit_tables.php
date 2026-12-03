<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Credo export audit (2026-11-25): Credo's transactions export (CSV),
 * uploaded on Payment Checks and matched against the portal's payments.
 *
 * credo_export_uploads: each uploaded file and its parsed rows.
 * credo_export_decisions: what an admin decided for a Credo row missing on
 *   the portal (SKIP, or ADDED with the payment made) or a portal payment
 *   not on Credo (KEEP). Kept across uploads, so a newer export doesn't ask
 *   again.
 *
 * Two new tables; nothing existing changes. Safe to run twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('credo_export_uploads')) {
            Schema::create('credo_export_uploads', function (Blueprint $table) {
                $table->increments('id');
                $table->string('file_name', 255);
                $table->unsignedInteger('row_count');
                $table->longText('rows');
                $table->unsignedInteger('uploaded_by')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
            });
        }
        if (! Schema::hasTable('credo_export_decisions')) {
            Schema::create('credo_export_decisions', function (Blueprint $table) {
                $table->increments('id');
                $table->string('kind', 20);   // CREDO_ROW (key: Credo transaction reference) | PORTAL_PAYMENT (key: payment id)
                $table->string('item_key', 120);
                $table->string('action', 20); // SKIP | ADDED | KEEP
                $table->unsignedInteger('payment_id')->nullable();
                $table->string('note', 400)->nullable();
                $table->unsignedInteger('decided_by')->nullable();
                $table->dateTime('created_at')->useCurrent();
                $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
                $table->unique(['kind', 'item_key']);
                $table->foreign('decided_by')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('credo_export_decisions');
        Schema::dropIfExists('credo_export_uploads');
    }
};
