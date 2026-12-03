<?php

namespace App\Console\Commands;

use App\Models\User\Student;
use App\Modules\Document\Services\DocumentStorage;
use Illuminate\Console\Command;

/**
 * Backend brief item 10.6 (2026-09-28): the admission passport photo never
 * reached the student record for any student created before
 * StudentCreationService::passportPhotoUrl() started copying it. One-off,
 * idempotent — only ever fills a `passport_photo` that's currently null,
 * from that student's own accepted admission's `passport` document.
 */
class BackfillStudentPassportPhotos extends Command
{
    protected $signature = 'students:backfill-passport-photos';

    protected $description = 'Copy the admission passport photo into students.passport_photo for every existing student missing one';

    public function handle(): int
    {
        $students = Student::query()
            ->whereNull('passport_photo')
            ->whereNotNull('admission_id')
            ->with('admission.application.documents')
            ->get();

        $this->info("Checking {$students->count()} student(s) with no passport photo on record...");

        $filled = 0;
        foreach ($students as $student) {
            $passport = $student->admission?->application?->documents->firstWhere('document_type', 'passport');
            if ($passport === null) {
                continue;
            }

            $url = DocumentStorage::urlFor($passport->file_path, route('admissions.applications.documents.download', [
                'applicationId' => $passport->application_id,
                'docId' => $passport->id,
            ]));

            $student->update(['passport_photo' => $url]);
            $filled++;
        }

        $this->info("Filled {$filled} student(s).");

        return self::SUCCESS;
    }
}
