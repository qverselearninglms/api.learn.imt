<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_alert_dispatches', function (Blueprint $table) {
            $table->id(); $table->string('alert_key', 160)->unique(); $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('ai_worker_heartbeats', function (Blueprint $table) {
            $table->id(); $table->string('worker', 80)->unique(); $table->timestamp('last_seen_at'); $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_worker_heartbeats');
        Schema::dropIfExists('ai_alert_dispatches');
    }
};
