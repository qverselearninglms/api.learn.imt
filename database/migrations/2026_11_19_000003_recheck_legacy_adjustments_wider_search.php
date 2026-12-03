<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The old-reference search for old-portal adjustments was widened (2026-11-19): check them again. */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('payments')->whereRaw('UPPER(gateway) = ?', ['LEGACY'])->where('gateway_check_status', 'NOT_CHECKABLE')
            ->update(['gateway_check_status' => null, 'gateway_check_message' => null, 'gateway_check_amount' => null, 'gateway_checked_at' => null]);
    }

    public function down(): void
    {
    }
};
