<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The old portal's payment_logs table, uploaded from Payment Checks
 * (2026-11-19): the exported rows are kept here, matched receipt by receipt
 * to the migrated people and invoices, then applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legacy_payment_log_uploads')) {
            return;
        }
        Schema::create('legacy_payment_log_uploads', function (Blueprint $table) {
            $table->increments('id');
            $table->string('file_name', 255);
            $table->string('sha256', 64);
            $table->unsignedInteger('row_count');
            $table->longText('rows');                         // json: the exported rows, as in the file
            $table->unsignedInteger('uploaded_by')->nullable();
            $table->dateTime('applied_at')->nullable();
            $table->unsignedInteger('applied_by')->nullable();
            $table->longText('result')->nullable();           // json: what applying did, receipt by receipt
            $table->timestamps();

            $table->foreign('uploaded_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('applied_by')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_payment_log_uploads');
    }
};
