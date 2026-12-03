<?php

namespace App\Console\Commands;

use App\Modules\MoodleSync\Support\StructureUsage;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Lists the faculties, departments and programmes the old-portal migration
 * CREATED (legacy_run_records), with what still uses each one and whether
 * an LMS category maps to it (2026-11-13: "ODL General Studies" and
 * "Natural Sciences" programmes turned up that nobody created by hand).
 *
 *   php artisan qhub:legacy-structure                 (list)
 *   php artisan qhub:legacy-structure --delete-empty  (delete those nothing uses; asks first)
 *   php artisan qhub:legacy-structure --default-programme=ECO-DEGREE
 *       (people with no department go to this programme on later runs,
 *        instead of a re-made "ODL General Studies")
 */
class LegacyStructureCommand extends Command
{
    protected $signature = 'qhub:legacy-structure
        {--delete-empty : delete created rows that nothing refers to}
        {--default-programme= : programme code that people with no (valid) department go to on later migration runs}';

    protected $description = 'List the faculties, departments and programmes the legacy migration created, and what uses them';

    private const TABLES = ['programs' => 'Programme', 'departments' => 'Department', 'faculties' => 'Faculty'];

    public function handle(StructureUsage $usage): int
    {
        if ($code = $this->option('default-programme')) {
            $id = DB::table('programs')->where('code', $code)->value('id');
            if ($id === null) {
                $this->error("No programme with code $code.");

                return self::FAILURE;
            }
            foreach (\App\Modules\LegacyMigration\Support\DefaultProgramme::pointAt((int) $id) as $note) {
                $this->info($note);
            }

            return self::SUCCESS;
        }
        $empty = [];
        foreach (self::TABLES as $table => $label) {
            $created = DB::table('legacy_run_records')->where('new_table', $table)->get(['new_id', 'run_id'])->keyBy('new_id');
            $this->info("{$label}s created by the migration: ".$created->count());
            foreach (DB::table($table)->whereIn('id', $created->keys()->all())->orderBy('id')->get() as $row) {
                $uses = $usage->uses($table, (int) $row->id);
                $inLms = $usage->subtreeInLms($table, (int) $row->id);
                $this->line(sprintf('  #%d %s (%s) - run #%d - %s - %s',
                    $row->id, $row->name, $row->code ?? '', $created[$row->id]->run_id,
                    $inLms ? 'linked to the LMS' : 'NOT in the LMS',
                    $uses === [] ? 'nothing uses it' : 'used by '.collect($uses)->map(fn ($n, $k) => "$k: $n")->implode(', ')));
                if ($uses === [] && ! $inLms) {
                    $empty[] = [$table, (int) $row->id, "$label #{$row->id} {$row->name}"];
                }
            }
        }

        if (! $this->option('delete-empty')) {
            if ($empty !== []) {
                $this->line('');
                $this->line(count($empty).' created row(s) are used by nothing; --delete-empty removes them.');
            }

            return self::SUCCESS;
        }
        if ($empty === []) {
            $this->info('Nothing to delete.');

            return self::SUCCESS;
        }
        $this->line('Will delete: '.implode('; ', array_column($empty, 2)));
        if (! $this->confirm('Delete these?')) {
            return self::SUCCESS;
        }
        // Programmes first: a department is only free once its programmes are gone.
        foreach ($empty as [$table, $id, $what]) {
            $kept = $usage->deleteIfUnused($table, $id);
            $kept === null ? $this->info("Deleted $what") : $this->warn("Kept $what: $kept");
        }

        return self::SUCCESS;
    }
}
