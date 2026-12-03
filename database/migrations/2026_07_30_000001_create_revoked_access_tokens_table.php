<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Deny-list for access tokens revoked before their natural exp (logout).
        // Rows are opportunistically pruned once expires_at is past — see
        // AuthTokenService::revokeAccessToken() — so this stays small.
        Schema::create('revoked_access_tokens', function (Blueprint $table) {
            $table->string('jti', 36)->primary();
            $table->dateTime('expires_at');
            $table->dateTime('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revoked_access_tokens');
    }
};
