<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feature_registry', function (Blueprint $table) {
            $table->increments('id');
            $table->string('key', 50)->unique();
            $table->string('label', 100);
            $table->string('category', 50)->nullable();
            $table->json('dependencies')->nullable();
            $table->boolean('default_enabled')->default(false);
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();
            $table->dateTime('deleted_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feature_registry');
    }
};
