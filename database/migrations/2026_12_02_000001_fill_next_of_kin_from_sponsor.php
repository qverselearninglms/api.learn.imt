<?php

use App\Modules\LegacyMigration\Support\LegacyApplicationRow;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Applications brought over from the old portal whose form had no next of
 * kin got "Not provided" placeholders (2026-12-02). Where a person sponsored
 * the applicant (not themselves, not an employer), the sponsor becomes the
 * next of kin. Only placeholder fields are replaced; anything real is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        $placeholderPhone = config('legacy_migration.defaults.guardian_phone');
        $placeholderAddress = config('legacy_migration.defaults.address');

        DB::table('admission_applications')
            ->where('next_of_kin_name', config('legacy_migration.defaults.guardian_name'))
            ->whereNotNull('sponsor_name')
            ->orderBy('id')
            ->get()
            ->each(function (object $a) use ($placeholderPhone, $placeholderAddress) {
                if (! LegacyApplicationRow::sponsorAsNextOfKin($a->sponsor_name, $a->sponsor_relationship, (string) $a->first_name, (string) $a->last_name)) {
                    return;
                }
                $update = ['next_of_kin_name' => $a->sponsor_name, 'updated_at' => now()];
                if (in_array($a->next_of_kin_relationship, [null, '', 'Not provided'], true) && filled($a->sponsor_relationship)) {
                    $update['next_of_kin_relationship'] = $a->sponsor_relationship;
                }
                if (in_array($a->next_of_kin_phone_number, [null, '', $placeholderPhone], true) && filled($a->sponsor_phone_number)) {
                    $update['next_of_kin_phone_number'] = $a->sponsor_phone_number;
                }
                if (in_array($a->next_of_kin_address, [null, '', $placeholderAddress], true) && filled($a->sponsor_contact_address)) {
                    $update['next_of_kin_address'] = $a->sponsor_contact_address;
                }
                if (blank($a->next_of_kin_email ?? null) && filled($a->sponsor_email)) {
                    $update['next_of_kin_email'] = $a->sponsor_email;
                }
                DB::table('admission_applications')->where('id', $a->id)->update($update);
            });
    }

    public function down(): void
    {
        // Data fill; nothing to undo safely.
    }
};
