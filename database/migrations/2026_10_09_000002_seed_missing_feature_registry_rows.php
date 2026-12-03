<?php

use Database\Seeders\FeatureRegistrySeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Found live 2026-10-09: production's feature_registry only held the
 * moodle_category_automap row (added by 2026_10_09_000001) — deploys never
 * run FeatureRegistrySeeder — so Feature Access listed just that one feature
 * and refused to save it ("requires moodle_lms": the dependency wasn't in the
 * registry at all). Inserts every catalogue row that's missing. Rows that
 * already exist are left exactly as an admin set them.
 */
return new class extends Migration
{
    public function up(): void
    {
        $existing = DB::table('feature_registry')->pluck('key')->all();

        foreach (FeatureRegistrySeeder::rows() as $row) {
            if (in_array($row['key'], $existing, true)) {
                continue;
            }

            DB::table('feature_registry')->insert([
                'key' => $row['key'],
                'label' => $row['label'],
                'category' => $row['category'],
                'dependencies' => json_encode($row['dependencies']),
                'default_enabled' => $row['default_enabled'],
            ]);
        }
    }

    public function down(): void
    {
        // Left in place: admins may have changed flags that depend on these rows.
    }
};
