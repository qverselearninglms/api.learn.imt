<?php

namespace App\Console\Commands;

use App\Modules\Academic\Services\AcademicUnitMirrorService;
use Illuminate\Console\Command;

/**
 * Manual/dry-run entry point for AcademicUnitMirrorService — migration
 * ...000009 already runs this same logic automatically on every deploy
 * (see that migration's docblock for why), so this command exists for
 * local inspection and for re-running the mirror safely at any time
 * (idempotent) rather than as a required manual step before deploying.
 *
 *   php artisan academic-structure:mirror-legacy
 */
class MirrorLegacyAcademicHierarchyCommand extends Command
{
    protected $signature = 'academic-structure:mirror-legacy';
    protected $description = 'Mirror existing Faculty/Department/Program/Level/Semester rows into the generic AcademicUnit tree, and backfill MoodleSyncCategory.academic_unit_id';

    public function handle(AcademicUnitMirrorService $service): int
    {
        $result = $service->mirror();

        $this->line("Faculties mirrored:   {$result['faculties']}");
        $this->line("Departments mirrored: {$result['departments']}");
        $this->line("Programs mirrored:    {$result['programs']}");
        $this->line("Levels mirrored (unparented — admin assigns per program branch):    {$result['levels']}");
        $this->line("Semesters mirrored (unparented — admin assigns per program branch): {$result['semesters']}");
        $this->line("MoodleSyncCategory rows backfilled: {$result['categoriesBackfilled']}");

        if ($result['unmappedCategoryIds'] !== []) {
            $ids = implode(', ', $result['unmappedCategoryIds']);
            $this->warn("Unmapped MoodleSyncCategory rows (no matching AcademicUnit found): {$ids}");
            $this->warn('These must resolve to zero before the finalize migration can run — it aborts otherwise.');
        }

        $this->info('Legacy hierarchy mirrored into academic_units.');

        return self::SUCCESS;
    }
}
