<?php

namespace App\Modules\LegacyMigration\Reconcile;

use App\Modules\LegacyMigration\Support\LegacyValues;
use Illuminate\Support\Facades\DB;

/**
 * The old portal's people as they are now (2026-11-26), read live through
 * the migration's `legacy` connection: application_payments (the main
 * login), plus users with role STUDENT not already in it (same email).
 * Reg numbers issued after the migration ran show up here.
 */
class OldPortalSource
{
    /** @return list<array<string, mixed>> */
    public function people(): array
    {
        $legacy = DB::connection('legacy');
        $out = [];
        $seen = [];
        foreach ($legacy->table('application_payments')->whereNull('deleted_at')->orderBy('id')->get() as $r) {
            $email = LegacyValues::email($r->email ?? null);
            $out[] = $this->row('application_payments', $r, $email);
            if ($email !== null) {
                $seen[$email] = true;
            }
        }
        foreach ($legacy->table('users')->whereNull('deleted_at')->where('role', 'STUDENT')->orderBy('id')->get() as $r) {
            $email = LegacyValues::email($r->email ?? null);
            if ($email !== null && isset($seen[$email])) {
                continue;
            }
            $out[] = $this->row('users', $r, $email);
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private function row(string $table, object $r, ?string $email): array
    {
        $reg = trim((string) ($r->reg_number ?? ''));

        return [
            'table' => $table,
            'id' => (int) $r->id,
            'email' => $email,
            'name' => trim(($r->first_name ?? '').' '.($r->last_name ?? '')),
            'regNumber' => $reg !== '' ? $reg : null,
            'admissionStatus' => $r->admission_status ?? null,
            'session' => LegacyValues::session($r->academic_session ?? null),
            'acceptance' => $r->acceptance_fee_payment_status ?? null,
            'tuitionStatus' => $r->tuition_payment_status ?? null,
            'tuitionAmountPaid' => (float) ($r->tuition_amount_paid ?? 0),
            'denial' => trim((string) ($r->reason_for_denial ?? '')) ?: null,
            'status' => $r->status ?? null,
        ];
    }
}
