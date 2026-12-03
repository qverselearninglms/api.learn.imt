<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Supporting documents for a deferment request (2026-12-03): a medical report, a letter, ... */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('student_deferment_documents')) {
            return;
        }

        Schema::create('student_deferment_documents', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('deferment_id');
            $table->string('file_name', 255);
            $table->string('file_path', 1000);
            $table->string('mime_type', 100)->nullable();
            $table->unsignedInteger('file_size')->nullable();
            $table->timestamps();

            $table->foreign('deferment_id')->references('id')->on('student_deferments')->cascadeOnDelete();
            $table->index('deferment_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('student_deferment_documents');
    }
};
