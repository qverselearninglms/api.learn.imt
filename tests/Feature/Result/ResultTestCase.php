<?php

namespace Tests\Feature\Result;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\MajorProgram;
use App\Models\Academic\Program;
use App\Models\Academic\Semester;
use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\Course\Course;
use App\Models\Course\CourseOffering;
use App\Models\Course\CourseOfferingLecturer;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\MoodleSync\MoodleSyncCourse;
use App\Models\MoodleSync\MoodleSyncUser;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\Result\GradeScale;
use App\Models\Result\GradingScheme;
use App\Models\Result\ResultPolicy;
use App\Models\User;
use App\Models\User\Lecturer;
use App\Models\User\Student;
use App\Modules\Result\Services\MoodleGradebookReader;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Tests\TestCase;

/**
 * Builds one synthetic major program with a 30/70 scheme, an offering linked to
 * a (fake) Moodle course and three enrolled students. Everything runs inside a
 * rolled-back transaction; Moodle itself is replaced by a fake gradebook reader,
 * and the notification/aggregate jobs are faked so nothing is ever sent.
 */
abstract class ResultTestCase extends TestCase
{
    use DatabaseTransactions;

    protected MajorProgram $mp;
    protected AcademicSession $session;
    protected Semester $semester;
    protected Department $dept;
    protected Program $program;
    protected Course $course;
    protected CourseOffering $offering;
    protected MoodleSyncCourse $sync;
    protected GradingScheme $scheme;
    /** @var array<string, Student> */
    protected array $students = [];
    protected int $moodleCourseId = 990001;
    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([\App\Modules\Result\Jobs\NotifyResultsPublishedJob::class, \App\Modules\Result\Jobs\RecomputeAggregatesJob::class]);
        $this->buildWorld();
    }

    protected function uniq(): string
    {
        return 'T'.substr(md5(uniqid('', true)), 0, 8).(++$this->seq);
    }

    protected function makeUser(string $role, array $attrs = [], ?int $scopedMajorProgramId = null): User
    {
        $u = $this->uniq();
        $user = User::query()->create($attrs + ['email' => "$u@test.local", 'username' => $u, 'first_name' => ucfirst($role), 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', $role)->value('id'), 'major_program_id' => $scopedMajorProgramId]);

        return $user->fresh();
    }

    protected function buildWorld(): void
    {
        $u = $this->uniq();
        $this->mp = MajorProgram::query()->create(['code' => $u, 'name' => "MP $u"]);
        $this->session = AcademicSession::query()->create(['major_program_id' => $this->mp->id, 'name' => $u, 'start_date' => '2026-01-01', 'end_date' => '2026-12-31']);
        $this->semester = Semester::query()->create(['academic_session_id' => $this->session->id, 'name' => 'First', 'start_date' => '2026-01-01', 'end_date' => '2026-06-30']);
        $faculty = Faculty::query()->create(['name' => "Fac $u", 'code' => substr($u, 0, 10), 'major_program_id' => $this->mp->id]);
        $this->dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Dept $u", 'code' => substr($u, 0, 10)]);
        $this->program = Program::query()->create(['department_id' => $this->dept->id, 'major_program_id' => $this->mp->id, 'name' => "Prog $u", 'code' => substr($u, 0, 10), 'degree_type' => 'BSC', 'duration_years' => 4, 'min_credit_units' => 120]);
        $this->course = Course::query()->create(['code' => "C$u", 'title' => "Course $u", 'credit_units' => 3, 'course_type' => 'DEPARTMENTAL', 'owning_department_id' => $this->dept->id]);
        $this->offering = CourseOffering::query()->create(['course_id' => $this->course->id, 'academic_session_id' => $this->session->id, 'semester_id' => $this->semester->id]);
        $this->sync = MoodleSyncCourse::query()->create(['course_offering_id' => $this->offering->id, 'moodle_course_id' => $this->moodleCourseId, 'moodle_short_name' => $u, 'moodle_full_name' => $u, 'sync_status' => 'SYNCED', 'sync_direction' => 'BIDIRECTIONAL']);

        $this->scheme = $this->makeScheme(30, 70, "Scheme $u");
        ResultPolicy::forMajorProgram($this->mp->id)->update(['default_grading_scheme_id' => $this->scheme->id, 'fee_gate_enabled' => false]);

        foreach (['a', 'b', 'c'] as $i => $key) {
            $this->students[$key] = $this->makeStudent($key, 5000 + $i);
        }
    }

    protected function makeScheme(int $ca, int $exam, string $name, ?int $majorProgramId = null): GradingScheme
    {
        $scheme = GradingScheme::query()->create(['name' => $name, 'scheme_type' => 'SIMPLE_AVERAGE', 'pass_mark' => 40, 'ca_weight_percent' => $ca, 'exam_weight_percent' => $exam, 'is_active' => true, 'major_program_id' => $majorProgramId]);
        foreach ([['F', 0, 39.99, 0], ['D', 40, 49.99, 2], ['C', 50, 59.99, 3], ['B', 60, 69.99, 4], ['A', 70, 100, 5]] as [$g, $min, $max, $pt]) {
            GradeScale::query()->create(['grading_scheme_id' => $scheme->id, 'grade' => $g, 'min_score' => $min, 'max_score' => $max, 'grade_point' => $pt]);
        }

        return $scheme;
    }

    protected function makeStudent(string $key, int $moodleUserId): Student
    {
        $user = $this->makeUser('student');
        $student = Student::query()->create(['user_id' => $user->id, 'matric_number' => 'M'.$this->uniq(), 'program_id' => $this->program->id, 'entry_mode' => 'UTME', 'mode_of_study' => 'FULL_TIME', 'admission_date' => '2026-01-01']);
        StudentEnrollment::query()->create(['student_id' => $student->id, 'offering_id' => $this->offering->id, 'semester_id' => $this->semester->id, 'status' => 'ENROLLED']);
        MoodleSyncUser::query()->create(['user_id' => $user->id, 'moodle_user_id' => $moodleUserId + $this->seq * 1000, 'moodle_username' => $user->username, 'moodle_role' => 'student', 'sync_direction' => 'BIDIRECTIONAL']);
        $student->moodleUserId = $moodleUserId + $this->seq * 1000;

        return $student;
    }

    /**
     * Fake Moodle gradebook: CA1(10) idnumber CA1, CA2(20) idnumber CA2, EXAM(70) idnumber EXAM1, plus optionally an
     * unmapped "Misc" item. $cells = [studentKey => [itemId => grade]].
     */
    protected function fakeMoodle(array $cells, bool $withUnmapped = false, array $weights = []): void
    {
        $items = [
            ['id' => 101, 'name' => 'Quiz 1', 'idnumber' => 'CA1', 'categoryId' => null, 'max' => 10.0],
            ['id' => 102, 'name' => 'Assignment', 'idnumber' => 'CA2', 'categoryId' => null, 'max' => 20.0],
            ['id' => 103, 'name' => 'Exam', 'idnumber' => 'EXAM1', 'categoryId' => null, 'max' => 70.0],
        ];
        foreach ($items as &$it) {
            $it['weight'] = $weights[$it['id']] ?? null;
        }
        unset($it);
        if ($withUnmapped) {
            $items[] = ['id' => 104, 'name' => 'Misc', 'idnumber' => null, 'categoryId' => null, 'max' => 5.0];
        }
        $grades = [];
        foreach ($cells as $key => $byItem) {
            foreach ($byItem as $itemId => $grade) {
                $grades[] = ['itemId' => $itemId, 'userId' => $this->students[$key]->moodleUserId, 'grade' => (float) $grade, 'feedback' => null, 'modifiedAt' => 1780000000];
            }
        }

        $this->app->instance(MoodleGradebookReader::class, new class($items, $grades) extends MoodleGradebookReader {
            public function __construct(private array $i, private array $g)
            {
            }

            public function items(int $moodleCourseId): array
            {
                return $this->i;
            }

            public function categories(int $moodleCourseId): array
            {
                return [];
            }

            public function grades(array $itemIds): array
            {
                return array_values(array_filter($this->g, fn ($x) => in_array($x['itemId'], $itemIds, true)));
            }
        });
    }

    /** Pull synchronously through the real service (bypasses HTTP). */
    protected function pull(): array
    {
        return app(\App\Modules\Result\Services\MoodleGradePuller::class)->pull($this->offering->fresh());
    }

    /** a: full marks set, b: missing CA2, c: nothing at all. */
    protected function standardCells(): array
    {
        return [
            'a' => [101 => 8, 102 => 15, 103 => 56],
            'b' => [101 => 10, 103 => 35],
            'c' => [],
        ];
    }

    protected function gradeOf(string $key): \App\Models\Result\Grade
    {
        return \App\Models\Result\Grade::query()->where('student_id', $this->students[$key]->id)->where('course_id', $this->course->id)->where('semester_id', $this->semester->id)->firstOrFail();
    }

    protected function base(string $path = ''): string
    {
        return '/api/v1/results'.$path;
    }

    protected function makeMandatoryInvoice(Student $student, string $status = 'PENDING'): Invoice
    {
        $fee = FeeType::query()->create(['name' => 'Mand '.$this->uniq(), 'amount' => 1000, 'category' => 'OTHER', 'is_mandatory' => true, 'session_id' => $this->session->id]);

        return Invoice::query()->create(['user_id' => $student->user_id, 'student_id' => $student->id, 'session_id' => $this->session->id, 'invoice_number' => 'INV'.$this->uniq(), 'fee_type_id' => $fee->id, 'amount' => 1000, 'due_date' => '2026-12-01', 'status' => $status, 'issued_by' => $student->user_id]);
    }
}
