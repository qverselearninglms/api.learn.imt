<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * demographics_workflow.md §2 — "a natural candidate for a one-time seed
 * migration... strongly recommended so the institution isn't starting from
 * zero." Seeds Nigeria + its 36 states + FCT, since this app is a Nigerian
 * university portal and this data is stable/public.
 *
 * Deliberately does NOT seed local_governments (774 LGAs nationwide) —
 * this module is meant to be the institution's single source of truth, and
 * seeding hundreds of LGA names from memory risks introducing exactly the
 * kind of unreliable/misspelled data this module exists to eliminate.
 * States are common, stable knowledge with low error risk; granular LGA
 * lists are not. Left for an admin to add via the real CRUD endpoints
 * (POST /demographics/local-governments) — the seed doesn't need to be
 * complete for the endpoints to work correctly on day one.
 */
return new class extends Migration
{
    public function up(): void
    {
        $now = now();

        $countryId = DB::table('countries')->insertGetId([
            'name' => 'Nigeria',
            'code' => 'NG',
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $states = [
            'Abia', 'Adamawa', 'Akwa Ibom', 'Anambra', 'Bauchi', 'Bayelsa', 'Benue', 'Borno',
            'Cross River', 'Delta', 'Ebonyi', 'Edo', 'Ekiti', 'Enugu', 'Gombe', 'Imo', 'Jigawa',
            'Kaduna', 'Kano', 'Katsina', 'Kebbi', 'Kogi', 'Kwara', 'Lagos', 'Nasarawa', 'Niger',
            'Ogun', 'Ondo', 'Osun', 'Oyo', 'Plateau', 'Rivers', 'Sokoto', 'Taraba', 'Yobe',
            'Zamfara', 'Federal Capital Territory',
        ];

        $rows = array_map(static fn(string $name) => [
            'country_id' => $countryId,
            'name' => $name,
            'code' => null,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ], $states);

        DB::table('states')->insert($rows);
    }

    public function down(): void
    {
        $countryId = DB::table('countries')->where('name', 'Nigeria')->value('id');

        if ($countryId !== null) {
            DB::table('local_governments')->whereIn('state_id', DB::table('states')->where('country_id', $countryId)->pluck('id'))->delete();
            DB::table('states')->where('country_id', $countryId)->delete();
            DB::table('countries')->where('id', $countryId)->delete();
        }
    }
};
