<?php

namespace App\Modules\AI\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Read-only support context; every query starts from the authenticated user (2026-12-08). */
final class AiStudentLookups
{
    public function contextFor(User $user, string $question): array
    {
        $text = mb_strtolower($question);
        $context = [];

        if (preg_match('/profile|programme|program|level|status|who am i/', $text)) {
            $context['profile'] = DB::table('students as s')->join('programs as p', 'p.id', '=', 's.program_id')
                ->join('levels as l', 'l.id', '=', 's.current_level_id')->where('s.user_id', $user->id)
                ->first(['p.name as programme', 'l.name as level', 's.status']);
        }

        if (preg_match('/course|registration|registered|enrol|enroll|material|tutor/', $text)) {
            $studentId = DB::table('students')->where('user_id', $user->id)->value('id');
            $context['registered_courses'] = $studentId ? DB::table('student_enrollments as e')
                ->join('course_offerings as o', 'o.id', '=', 'e.offering_id')->join('courses as c', 'c.id', '=', 'o.course_id')
                ->join('semesters as sem', 'sem.id', '=', 'e.semester_id')->join('academic_sessions as ses', 'ses.id', '=', 'sem.academic_session_id')
                ->leftJoin('moodle_sync_courses as mc', function ($join) { $join->on('mc.course_offering_id', '=', 'o.id')->where('mc.moodle_course_id', '=', DB::raw('(SELECT MAX(mc2.moodle_course_id) FROM moodle_sync_courses mc2 WHERE mc2.course_offering_id = o.id)')); })
                ->where('e.student_id', $studentId)->where('e.status', 'ENROLLED')->orderByDesc('ses.start_date')
                ->limit(30)->get(['c.code', 'c.title', 'sem.name as semester', 'ses.name as session', 'e.status', 'mc.moodle_course_id']) : [];
        }

        if (preg_match('/timetable|class|lecture time|schedule/', $text)) {
            $studentId = DB::table('students')->where('user_id', $user->id)->value('id');
            $context['timetable'] = $studentId ? DB::table('class_schedules as cs')->join('student_enrollments as e', 'e.offering_id', '=', 'cs.offering_id')
                ->join('course_offerings as o', 'o.id', '=', 'e.offering_id')->join('courses as c', 'c.id', '=', 'o.course_id')->where('e.student_id', $studentId)->where('e.status', 'ENROLLED')
                ->limit(30)->get(['c.code', 'cs.day_of_week', 'cs.start_time', 'cs.end_time', 'cs.venue', 'cs.class_type']) : [];
        }

        if (preg_match('/quiz|assessment|assignment|due date|deadline/', $text)) {
            $studentId = DB::table('students')->where('user_id', $user->id)->value('id');
            $context['upcoming_assessments'] = $studentId ? DB::table('moodle_sync_assessments as a')
                ->join('moodle_sync_courses as mc', 'mc.id', '=', 'a.moodle_sync_course_id')
                ->join('student_enrollments as e', 'e.offering_id', '=', 'mc.course_offering_id')
                ->join('course_offerings as o', 'o.id', '=', 'mc.course_offering_id')->join('courses as c', 'c.id', '=', 'o.course_id')
                ->where('e.student_id', $studentId)->where('e.status', 'ENROLLED')->where('a.is_visible', true)
                ->where(fn ($q) => $q->whereNull('a.due_date')->orWhere('a.due_date', '>=', now()))
                ->orderBy('a.due_date')->limit(20)->get(['c.code', 'a.name', 'a.assessment_type', 'a.due_date']) : [];
        }

        if (preg_match('/fee|invoice|payment|balance|paid/', $text)) {
            $context['fees'] = DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')
                ->where('i.user_id', $user->id)->whereNotIn('i.status', ['CANCELLED'])->orderByDesc('i.due_date')->limit(20)
                ->get(['f.name as fee', 'i.amount', 'i.status', 'i.due_date']);
        }

        return array_filter($context, static fn ($value) => $value !== null && $value !== []);
    }
}
