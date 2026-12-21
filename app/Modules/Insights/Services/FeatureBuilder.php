<?php

namespace App\Modules\Insights\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns what the portal already stores (grades, CGPA, invoices, practice
 * tests, AI use, logins) plus the new usage events into the 0..1 inputs
 * ModelCatalog describes, and into a readable profile per user (2026-12-14).
 * Everything is bulk-queried once per run, so a nightly pass over every
 * user is a handful of queries, not one per student.
 */
final class FeatureBuilder
{
    /** @var array<int, list<string>> user id => active dates (Y-m-d), last 60 days */
    private array $activity = [];
    private Carbon $now;

    public function __construct() { $this->now = now(); }

    public function at(Carbon $now): self { $this->now = $now; $this->activity = []; return $this; }

    /** @param list<int> $userIds */
    public function loadActivity(array $userIds): void
    {
        if ($userIds === []) return;
        $from = $this->now->copy()->subDays(60)->startOfDay();
        $add = function (Collection $rows) {
            foreach ($rows as $r) $this->activity[(int) $r->user_id][] = (string) $r->d;
        };
        foreach (array_chunk($userIds, 2000) as $ids) {
            $add(DB::table('insight_events')->whereIn('user_id', $ids)->where('created_at', '>=', $from)->where('created_at', '<=', $this->now)->selectRaw('user_id, DATE(created_at) as d')->distinct()->get());
            $add(DB::table('ai_requests')->whereIn('user_id', $ids)->where('created_at', '>=', $from)->where('created_at', '<=', $this->now)->selectRaw('user_id, DATE(created_at) as d')->distinct()->get());
            $add(DB::table('ai_practice_attempts')->whereIn('user_id', $ids)->where('created_at', '>=', $from)->where('created_at', '<=', $this->now)->selectRaw('user_id, DATE(created_at) as d')->distinct()->get());
            $add(DB::table('users')->whereIn('id', $ids)->whereNotNull('last_login_at')->where('last_login_at', '>=', $from)->where('last_login_at', '<=', $this->now)->selectRaw('id as user_id, DATE(last_login_at) as d')->get());
        }
        foreach ($this->activity as $id => $dates) { $dates = array_values(array_unique($dates)); sort($dates); $this->activity[$id] = $dates; }
    }

    /** @return array{days_inactive: float, active_days: float, activity_drop: float, last_active: ?string, active_days_raw: int} */
    public function activityFeatures(int $userId): array
    {
        $dates = $this->activity[$userId] ?? [];
        $today = $this->now->copy()->startOfDay();
        $last = $dates ? Carbon::parse(end($dates)) : null;
        $daysInactive = $last ? $last->diffInDays($today) : 30;
        $in = fn (int $fromDaysAgo, int $toDaysAgo) => count(array_filter($dates, fn ($d) => ($ago = Carbon::parse($d)->diffInDays($today)) < $fromDaysAgo && $ago >= $toDaysAgo));
        $recent = $in(14, 0); $before = $in(28, 14);
        $drop = $before > 0 ? max(0.0, min(1.0, 1 - $recent / $before)) : 0.0;

        return ['days_inactive' => min(1.0, $daysInactive / 30), 'active_days' => min(1.0, $in(30, 0) / 20), 'activity_drop' => $drop, 'last_active' => $last?->toDateString(), 'active_days_raw' => $in(30, 0)];
    }

    /** @return Collection<int, object> students (id, user_id, program_id, current_level_id, current_cgpa) who are ACTIVE */
    public function activeStudents(?array $userIds = null): Collection
    {
        return DB::table('students')->where('status', 'ACTIVE')->when($userIds, fn ($q) => $q->whereIn('user_id', $userIds))
            ->get(['id', 'user_id', 'program_id', 'current_level_id', 'current_cgpa', 'matric_number']);
    }

    public function gpaShare(?float $cgpa): float
    {
        return $cgpa === null ? 0.5 : max(0.0, min(1.0, $cgpa / (float) config('insights.gpa_scale', 5)));
    }

    /** @return array<int, int> student id => latest outstanding carry-over units */
    public function carryovers(array $studentIds): array
    {
        if ($studentIds === []) return [];
        return DB::table('student_session_standings')->whereIn('student_id', $studentIds)->orderBy('id')->get(['student_id', 'outstanding_carryover_units'])
            ->mapWithKeys(fn ($r) => [(int) $r->student_id => (int) $r->outstanding_carryover_units])->all();
    }

    /**
     * Enrolled offerings in the active session(s): one COURSE_RISK row each.
     *
     * @return Collection<int, object> (student_id, offering_id, course_id, semester_id, code, title)
     */
    public function activeEnrolments(array $studentIds): Collection
    {
        if ($studentIds === []) return collect();
        $sessions = DB::table('academic_sessions')->where('is_active', true)->pluck('id');
        return DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')->join('courses as c', 'c.id', '=', 'o.course_id')
            ->whereIn('e.student_id', $studentIds)->where('e.status', 'ENROLLED')->whereIn('o.academic_session_id', $sessions)
            ->get(['e.student_id', 'e.offering_id', 'o.course_id', 'o.semester_id', 'c.code', 'c.title']);
    }

    /**
     * Continuous-assessment rank inside each class (0 = lowest, 1 = highest),
     * so no assumption about a school's CA maximum is needed.
     *
     * @return array<string, float> "studentId:courseId:semesterId" => rank
     */
    public function caRanks(Collection $enrolments): array
    {
        $ranks = [];
        foreach ($enrolments->map(fn ($e) => $e->course_id.':'.$e->semester_id)->unique() as $key) {
            [$course, $semester] = explode(':', $key);
            $scores = DB::table('grades')->where('course_id', $course)->where('semester_id', $semester)->whereNotNull('ca_score')->orderBy('ca_score')->get(['student_id', 'ca_score']);
            $n = $scores->count();
            foreach ($scores->values() as $i => $g) $ranks[$g->student_id.':'.$key] = $n > 1 ? $i / ($n - 1) : 0.5;
        }
        return $ranks;
    }

    /** @return array<string, array{avg: float, attempts: int}> "userId:offeringId" => practice stats */
    public function practice(array $userIds): array
    {
        if ($userIds === []) return [];
        return DB::table('ai_practice_attempts as a')->join('ai_question_sets as s', 's.id', '=', 'a.question_set_id')
            ->whereIn('a.user_id', $userIds)->where('a.created_at', '<=', $this->now)->where('a.total', '>', 0)
            ->groupBy('a.user_id', 's.course_offering_id')
            ->selectRaw('a.user_id, s.course_offering_id, AVG(a.score / a.total) as avg, COUNT(*) as attempts')->get()
            ->mapWithKeys(fn ($r) => [$r->user_id.':'.$r->course_offering_id => ['avg' => (float) $r->avg, 'attempts' => (int) $r->attempts]])->all();
    }

    /** @return array<string, int> "userId:offeringId" => course events + study questions in the last 14 days */
    public function courseActivity(array $userIds): array
    {
        if ($userIds === []) return [];
        $from = $this->now->copy()->subDays(14);
        $out = [];
        foreach ([DB::table('insight_events')->whereNotNull('course_offering_id'), DB::table('ai_requests')->whereNotNull('course_offering_id')] as $q) {
            foreach ($q->whereIn('user_id', $userIds)->whereBetween('created_at', [$from, $this->now])->groupBy('user_id', 'course_offering_id')->selectRaw('user_id, course_offering_id, COUNT(*) as n')->get() as $r) {
                $out[$r->user_id.':'.$r->course_offering_id] = ($out[$r->user_id.':'.$r->course_offering_id] ?? 0) + (int) $r->n;
            }
        }
        return $out;
    }

    /** @return array<int, array{total: float, outstanding: float, overdue_days: int, invoice_ids: list<int>}> user id => this session's mandatory fees */
    public function fees(array $userIds): array
    {
        if ($userIds === []) return [];
        $sessions = DB::table('academic_sessions')->where('is_active', true)->pluck('id');
        $rows = DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')->whereIn('i.user_id', $userIds)->where('f.is_mandatory', true)
            ->where(fn ($q) => $q->whereIn('i.session_id', $sessions)->orWhereNull('i.session_id'))->whereNotIn('i.status', ['CANCELLED', 'WAIVED'])
            ->get(['i.id', 'i.user_id', 'i.amount', 'i.amount_paid', 'i.status', 'i.due_date']);
        $out = [];
        foreach ($rows as $r) {
            $o = &$out[(int) $r->user_id];
            $o ??= ['total' => 0.0, 'outstanding' => 0.0, 'overdue_days' => 0, 'invoice_ids' => []];
            $o['total'] += (float) $r->amount;
            if (in_array($r->status, ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'], true)) {
                $o['outstanding'] += max(0.0, (float) $r->amount - (float) $r->amount_paid);
                $o['invoice_ids'][] = (int) $r->id;
                if ($r->due_date && Carbon::parse($r->due_date)->lt($this->now)) $o['overdue_days'] = max($o['overdue_days'], Carbon::parse($r->due_date)->diffInDays($this->now));
            }
            unset($o);
        }
        return $out;
    }

    /** @return array<int, float> user id => share of past (other-session) invoices paid late or never */
    public function lateHistory(array $userIds): array
    {
        if ($userIds === []) return [];
        $sessions = DB::table('academic_sessions')->where('is_active', true)->pluck('id');
        return DB::table('invoices')->whereIn('user_id', $userIds)->whereNotIn('session_id', $sessions)->whereNotIn('status', ['CANCELLED', 'WAIVED'])
            ->groupBy('user_id')->selectRaw("user_id, AVG(CASE WHEN status <> 'PAID' OR (due_date IS NOT NULL AND updated_at > due_date) THEN 1 ELSE 0 END) as late")->get()
            ->mapWithKeys(fn ($r) => [(int) $r->user_id => (float) $r->late])->all();
    }
}
