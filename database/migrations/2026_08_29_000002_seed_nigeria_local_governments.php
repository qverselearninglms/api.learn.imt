<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * demographics_workflow.md §2. 2026_08_27_000006_seed_nigeria_states.php
 * deliberately skipped seeding local_governments (774 LGAs nationwide) —
 * "seeding hundreds of LGA names from memory risks introducing exactly the
 * kind of unreliable/misspelled data this module exists to eliminate."
 * This migration seeds them for real, from a real sourced dataset
 * (database/seeders/data/nigeria_states_lgas.json — {state name: [LGA
 * names]}, provided by the project owner rather than typed from memory),
 * closing the gap that migration left open on purpose.
 *
 * WHAT THIS ENABLES: the admin portal's admission form (and any other
 * state/LGA picker) does a real cascading dropdown — GET
 * /demographics/local-governments?stateId={id} returns only that state's
 * LGAs, filtered server-side, instead of one flat unfiltered list a
 * frontend would otherwise have to search/group itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        $dataPath = database_path('seeders/data/nigeria_states_lgas.json');
        if (! file_exists($dataPath)) {
            // Not fatal — this dataset is optional bulk data, not a hard
            // dependency of the Demographics module itself (Countries/
            // States still work without it, and admins can always add
            // LGAs one at a time via the real CRUD endpoint).
            return;
        }

        $lgasByStateName = json_decode(file_get_contents($dataPath), true, flags: JSON_THROW_ON_ERROR);

        // The dataset spells this state "Nassarawa" (double s); this app's
        // own states table (seeded in 2026_08_27_000006) uses "Nasarawa",
        // the correct/official spelling — the only name mismatch found
        // between the two, confirmed by diffing every other of the 37
        // names, which all match exactly.
        $nameAliases = ['Nassarawa' => 'Nasarawa'];

        $stateIdByName = DB::table('states')
            ->whereIn('country_id', DB::table('countries')->where('name', 'Nigeria')->pluck('id'))
            ->pluck('id', 'name');

        $now = now();
        $rows = [];
        $unmatchedStates = [];

        foreach ($lgasByStateName as $stateName => $lgaNames) {
            $resolvedName = $nameAliases[$stateName] ?? $stateName;
            $stateId = $stateIdByName[$resolvedName] ?? null;

            if ($stateId === null) {
                $unmatchedStates[] = $stateName;

                continue;
            }

            foreach ($lgaNames as $lgaName) {
                $rows[] = [
                    'state_id' => $stateId,
                    'name' => $lgaName,
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        if (! empty($unmatchedStates)) {
            // Fail loudly rather than silently seeding 36 states' worth of
            // LGAs and quietly skipping one — a mismatch here means either
            // the dataset or the states table has a name this migration
            // doesn't know how to reconcile yet.
            throw new RuntimeException('Could not match these dataset state names to a seeded state: ' . implode(', ', $unmatchedStates));
        }

        // unique(state_id, name) — chunk to stay well under MySQL's
        // max_allowed_packet on a single INSERT with ~790 rows.
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('local_governments')->insert($chunk);
        }
    }

    public function down(): void
    {
        $nigeriaStateIds = DB::table('states')
            ->whereIn('country_id', DB::table('countries')->where('name', 'Nigeria')->pluck('id'))
            ->pluck('id');

        DB::table('local_governments')->whereIn('state_id', $nigeriaStateIds)->delete();
    }
};
