<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * FCMB Transfer/Card integration. GATEWAY_TRANSFER/GATEWAY_CARD are
 * deliberately distinct from the existing BANK_TRANSFER/CARD values —
 * those two already mean "offline, admin-verified later" throughout
 * PaymentService (see verifyPayment()'s non-GATEWAY branch). Reusing them
 * for FCMB's real online Transfer/Card flows would have silently changed
 * that existing manual-verification behavior. The new values only ever
 * mean "online, gateway-verified", same as the existing GATEWAY value.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE payments MODIFY method ENUM('BANK_TRANSFER', 'CARD', 'USSD', 'GATEWAY', 'GATEWAY_TRANSFER', 'GATEWAY_CARD') NOT NULL");
    }

    public function down(): void
    {
        DB::table('payments')->whereIn('method', ['GATEWAY_TRANSFER', 'GATEWAY_CARD'])->update(['method' => 'GATEWAY']);
        DB::statement("ALTER TABLE payments MODIFY method ENUM('BANK_TRANSFER', 'CARD', 'USSD', 'GATEWAY') NOT NULL");
    }
};
