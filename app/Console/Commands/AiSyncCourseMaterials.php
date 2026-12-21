<?php

namespace App\Console\Commands;

use App\Modules\AI\Jobs\IngestMoodleCourseJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Queue a nightly change-detection pass across Moodle-linked offerings (2026-12-07). */
final class AiSyncCourseMaterials extends Command
{
    protected $signature = 'ai:sync-materials {--course= : Only this course offering ID}';
    protected $description = 'Refresh ingested AI study materials from Moodle';

    public function handle(): int
    {
        if (!Schema::hasTable('ai_jobs') || !Schema::hasTable('moodle_sync_courses')) return self::SUCCESS;
        $count = 0;
        foreach (DB::table('moodle_sync_courses')->whereNotNull('moodle_course_id')->when($this->option('course'), fn ($q, $id) => $q->where('course_offering_id', (int) $id))->get(['course_offering_id']) as $course) {
            $id = DB::table('ai_jobs')->insertGetId(['type' => 'INGESTION', 'subject_type' => 'CourseOffering', 'subject_id' => $course->course_offering_id, 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]);
            IngestMoodleCourseJob::dispatch((int) $course->course_offering_id, (int) $id);
            $count++;
        }
        $this->info("Queued material sync for {$count} Moodle-linked courses.");
        return self::SUCCESS;
    }
}
