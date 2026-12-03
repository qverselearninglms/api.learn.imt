<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\User\Student;
use App\Modules\Enrollment\Services\EntryTermService;
use Illuminate\Console\Command;

/**
 * New students registered outside the session they were admitted into
 * (2026-11-24). Until then a new student was shown their major program's
 * active term: with 2025/2026 still in its second semester, students
 * admitted into 2026/2027 registered for 100-level second-semester courses.
 * ActiveTermResolver::studentTerm() now starts them in their admission
 * session's first semester; this lists (and with --apply drops) the
 * registrations made before that fix.
 *
 * Same rules as the admin screen (EntryTermService). Dropped registrations
 * keep their row (status DROPPED) and are audited; Moodle is told.
 */
class NewStudentEntryTermRegistrations extends Command
{
    protected $signature = 'students:entry-term-registrations {--apply : Drop the listed registrations (default: list only)}';

    protected $description = 'List (or drop with --apply) new students\' course registrations outside their admission session';

    public function handle(EntryTermService $entryTerm): int
    {
        $rows = [];
        $students = array_values(array_filter($entryTerm->scan(), fn (array $s) => $s['wrongRegistrations'] !== []));
        foreach ($students as $s) {
            foreach ($s['wrongRegistrations'] as $r) {
                $rows[] = [$s['matricNumber'], $s['name'], $s['admittedInto']['name'], $r['courseCode'] ?? "enrollment {$r['enrollmentId']}", trim(($r['sessionName'] ?? '?').' '.($r['semesterName'] ?? '')), $r['moodleStatus'] ?? '-'];
            }
        }

        if ($rows === []) {
            $this->info('No new student is registered outside their admission session.');

            return self::SUCCESS;
        }

        $this->table(['Matric', 'Name', 'Admitted into', 'Course', 'Registered in', 'Moodle'], $rows);
        $this->line(count($rows).' registration(s) for '.count($students).' student(s).');

        if (! $this->option('apply')) {
            $this->comment('Nothing changed. Run again with --apply to drop these registrations so the students can register for their first-semester courses.');

            return self::SUCCESS;
        }

        $dropped = 0;
        foreach ($students as $s) {
            $student = Student::query()->findOrFail($s['studentId']);
            $actor = User::query()->findOrFail($student->user_id); // audit_logs.user_id is a foreign key
            $dropped += count($entryTerm->dropWrong($student, null, $actor, 'Registered outside the admission session (students:entry-term-registrations)'));
        }
        $this->info("{$dropped} registration(s) dropped.");

        return self::SUCCESS;
    }
}
