<?php

namespace App\Modules\Result\Services;

use App\Models\Result\CgpaHistory;
use App\Models\Result\Grade;
use App\Models\Result\TermResultSummary;
use App\Models\User\Student;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response as HttpResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Multi-Structure Portal restructure, README.md §9.4, api-v2.md
 * §"Student Results & Courses". Read-side counterpart to
 * GradingEngineService: given a student, returns whichever result shape
 * matches their Program's GradingScheme, and renders it as a downloadable
 * PDF. Only PUBLISHED grades are ever visible here — same gate every
 * other student-facing grade view already uses.
 */
class StudentResultService
{
    /** @return array{programCategory: string, schemeType: string, data: array<string, mixed>} */
    public function getResults(Student $student): array
    {
        $student->loadMissing('program.gradingScheme');

        return $student->program?->isCreditWeighted() ?? true
            ? $this->getCreditWeightedResults($student)
            : $this->getSimpleAverageResults($student);
    }

    private function getCreditWeightedResults(Student $student): array
    {
        $history = CgpaHistory::query()->with('semester')->where('student_id', $student->id)->orderBy('semester_id')->get();

        return [
            'programCategory' => $student->program?->program_category ?? 'DEGREE',
            'schemeType' => 'CREDIT_WEIGHTED_GPA',
            'data' => [
                'cgpa' => (float) ($student->current_cgpa ?? 0),
                'classOfDegree' => $this->classifyDegree((float) ($student->current_cgpa ?? 0)),
                'semesters' => $history->map(fn (CgpaHistory $row) => [
                    'semesterId' => $row->semester_id,
                    'semesterName' => $row->semester->name,
                    'gpa' => (float) $row->gpa,
                    'cgpa' => (float) $row->cgpa,
                    'totalCreditUnits' => $row->total_credit_units,
                ])->values()->all(),
            ],
        ];
    }

    private function getSimpleAverageResults(Student $student): array
    {
        $terms = TermResultSummary::query()->with('semester')->where('student_id', $student->id)->orderBy('semester_id')->get();

        return [
            'programCategory' => $student->program?->program_category ?? 'SECONDARY_SCHOOL',
            'schemeType' => 'SIMPLE_AVERAGE',
            'data' => [
                'terms' => $terms->map(function (TermResultSummary $term) use ($student) {
                    $subjects = Grade::query()->with(['course', 'gradeScale'])
                        ->where('student_id', $student->id)
                        ->where('semester_id', $term->semester_id)
                        ->where('status', 'PUBLISHED')
                        ->get()
                        ->map(fn (Grade $g) => [
                            'courseCode' => $g->course->code,
                            'courseTitle' => $g->course->title,
                            'totalScore' => $g->total_score !== null ? (float) $g->total_score : null,
                            'grade' => $g->gradeScale?->grade,
                        ]);

                    return [
                        'semesterId' => $term->semester_id,
                        'semesterName' => $term->semester->name,
                        'averageScore' => (float) $term->average_score,
                        'positionInClass' => $term->position_in_class,
                        'totalStudentsInClass' => $term->total_students_in_class,
                        'subjects' => $subjects->values()->all(),
                    ];
                })->values()->all(),
            ],
        ];
    }

    private function classifyDegree(float $cgpa): ?string
    {
        return match (true) {
            $cgpa >= 4.50 => 'First Class',
            $cgpa >= 3.50 => 'Second Class Upper',
            $cgpa >= 2.40 => 'Second Class Lower',
            $cgpa >= 1.50 => 'Third Class',
            $cgpa >= 1.00 => 'Pass',
            default => null,
        };
    }

    /** Renders a semester result as a PDF — transcript for credit-weighted programs, result sheet otherwise. */
    public function downloadSemesterResult(Student $student, int $semesterId): HttpResponse
    {
        $student->loadMissing('program.gradingScheme', 'user');
        $isCreditWeighted = $student->program?->isCreditWeighted() ?? true;

        $view = $isCreditWeighted ? 'results.transcript-semester' : 'results.term-result-sheet';

        $row = $isCreditWeighted
            ? CgpaHistory::query()->with('semester')->where('student_id', $student->id)->where('semester_id', $semesterId)->first()
            : TermResultSummary::query()->with('semester')->where('student_id', $student->id)->where('semester_id', $semesterId)->first();
        abort_if($row === null, Response::HTTP_NOT_FOUND, 'No published result found for that semester.');

        $grades = Grade::query()->with(['course', 'gradeScale'])->where('student_id', $student->id)->where('semester_id', $semesterId)->where('status', 'PUBLISHED')->get();

        return Pdf::loadView($view, ['student' => $student, 'row' => $row, 'grades' => $grades])
            ->stream("result-{$student->matric_number}-{$semesterId}.pdf");
    }
}
