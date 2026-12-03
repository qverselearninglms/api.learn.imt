<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Old-portal payments were imported with gateway "CREDO"; the resolver knows
 * "credo", so Payment checks said: Unknown payment gateway "CREDO"
 * (2026-11-18). Lowercased, and those failed checks cleared to run again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('payments')->where('gateway', 'CREDO')->update(['gateway' => 'credo']);
        DB::table('payments')->where('gateway_check_status', 'ERROR')
            ->where('gateway_check_message', 'like', '%Unknown payment gateway%')
            ->update(['gateway_check_status' => null, 'gateway_check_message' => null, 'gateway_check_amount' => null, 'gateway_checked_at' => null]);
    }

    public function down(): void
    {
    }
};
