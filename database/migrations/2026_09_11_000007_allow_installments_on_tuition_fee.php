<?php

use App\Modules\Fee\Services\PaymentService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Explicit product decision: tuition should support installments across
 * every payment gateway (the allow_installments check in
 * PaymentService::initiatePayment() runs before any gateway is even
 * contacted, so this was never gateway-specific). Every existing Tuition
 * Fee row predates PaymentService::createInvoiceForFeeType()'s matching
 * code fix and is stuck on the DB column's allow_installments=false
 * default - backfilling those existing rows here so the fix takes effect
 * immediately, not just for future auto-created fee types.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('fee_types')->where('name', PaymentService::TUITION_FEE)->update(['allow_installments' => true]);
    }

    public function down(): void
    {
        // Deliberately not reverted - this is a real product decision,
        // not a defect fix scoped to this migration's own effects.
    }
};
