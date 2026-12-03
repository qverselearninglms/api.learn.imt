<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * 2026-11-19: a Credo reference the old portal logged more than once is now
 * only counted in the run summary, not filed as one "nothing to fix" issue
 * per repeat - the old ones are removed. Old-portal adjustments can now be
 * looked up at Credo through the person's old references, so their earlier
 * "no receipt" results are cleared to be checked again.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('legacy_migration_issues')->where('code', 'DUPLICATE_RECEIPT')->delete();
        DB::table('payments')->whereRaw('UPPER(gateway) = ?', ['LEGACY'])->where('gateway_check_status', 'NOT_CHECKABLE')
            ->update(['gateway_check_status' => null, 'gateway_check_message' => null, 'gateway_check_amount' => null, 'gateway_checked_at' => null]);
    }

    public function down(): void
    {
    }
};
