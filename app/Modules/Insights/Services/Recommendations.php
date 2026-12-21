<?php

namespace App\Modules\Insights\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "For you": next steps and quick links per user, each with the reason it
 * is shown (2026-12-14). Live checks (fees, unread notices, work waiting
 * for review) are combined with the nightly predictions and with what this
 * user, and people in the same role, usually open. A suggestion the user
 * marked "not helpful" stays hidden for 7 days.
 */
final class Recommendations
{
    public function __construct(private readonly InsightEngine $engine) {}

    /** @return array{role: string, items: list<array>, quickLinks: list<array>} */
    /** @param ?string $activeRole the role the user has switched into, already checked against their roles */
    public function for(User $user, ?string $activeRole = null): array
    {
        $role = $activeRole ?? $this->engine->primaryRoles()[$user->id] ?? 'guest';
        $items = match ($role) {
            'student' => $this->student($user),
            'tutor' => $this->tutor($user),
            'super_admin', 'admin', 'director', 'dean', 'hod' => $this->staff($role),
            default => [],
        };
        $hidden = DB::table('insight_actions')->where('actor_id', $user->id)->whereIn('action', ['NOT_HELPFUL', 'DISMISSED'])->where('created_at', '>=', now()->subDays(7))->pluck('target')->flip();
        $items = array_values(array_filter($items, fn ($i) => !isset($hidden[$i['key']])));
        usort($items, fn ($a, $b) => $b['priority'] <=> $a['priority']);

        return ['role' => $role, 'items' => array_slice($items, 0, 6), 'quickLinks' => $this->quickLinks($user->id, $role)];
    }

    private function item(string $key, int $priority, string $title, string $body, string $href, string $why, string $kind): array
    {
        return compact('key', 'priority', 'title', 'body', 'href', 'why', 'kind');
    }

    private function student(User $user): array
    {
        $items = [];
        $studentId = DB::table('students')->where('user_id', $user->id)->value('id');
        $sessions = DB::table('academic_sessions')->where('is_active', true)->pluck('id');

        $owed = DB::table('invoices as i')->join('fee_types as f', 'f.id', '=', 'i.fee_type_id')->where('i.user_id', $user->id)->where('f.is_mandatory', true)
            ->whereIn('i.status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])->get(['i.amount', 'i.amount_paid', 'i.due_date']);
        if ($owed->isNotEmpty()) {
            $amount = $owed->sum(fn ($i) => max(0, (float) $i->amount - (float) $i->amount_paid));
            $due = $owed->pluck('due_date')->filter()->min();
            $overdue = $due && now()->gt($due);
            $items[] = $this->item('fees', $overdue ? 100 : 80, 'Pay your outstanding fees', 'You have ₦'.number_format($amount).' unpaid'.($due ? ($overdue ? ', which was due on '.date('j M Y', strtotime($due)) : ', due on '.date('j M Y', strtotime($due))) : '').'.',
                '/student/fees', 'Shown because your fee record has an unpaid mandatory invoice. Unpaid fees can hold back results and exam clearance.', 'FEES');
        }

        foreach (DB::table('insight_predictions as p')->join('course_offerings as o', 'o.id', '=', 'p.subject_id')->join('courses as c', 'c.id', '=', 'o.course_id')
            ->where('p.user_id', $user->id)->where('p.kind', 'COURSE_RISK')->whereIn('p.level', ['HIGH', 'MEDIUM'])->orderByDesc('p.score')->limit(3)
            ->get(['p.subject_id', 'p.level', 'p.reasons', 'c.code']) as $p) {
            $reasons = array_map(fn ($r) => lcfirst($r['text']), json_decode($p->reasons, true));
            $items[] = $this->item('practice:'.$p->subject_id, $p->level === 'HIGH' ? 90 : 60, 'Practise '.$p->code, 'A short practice test now helps you find and fix weak topics before the exam.',
                '/student/practice', 'Shown because '.($reasons ? implode('; ', $reasons) : 'this course may need more attention').' (from your activity and results so far).', 'STUDY');
        }

        if ($studentId) {
            $quiet = DB::table('student_enrollments as e')->join('course_offerings as o', 'o.id', '=', 'e.offering_id')->join('courses as c', 'c.id', '=', 'o.course_id')
                ->where('e.student_id', $studentId)->where('e.status', 'ENROLLED')->whereIn('o.academic_session_id', $sessions)
                ->whereExists(fn ($q) => $q->from('ai_documents as d')->whereColumn('d.course_offering_id', 'o.id')->where('d.status', 'READY'))
                ->whereNotExists(fn ($q) => $q->from('ai_requests as r')->whereColumn('r.course_offering_id', 'o.id')->where('r.user_id', $user->id)->where('r.created_at', '>=', now()->subDays(14)))
                ->limit(2)->get(['o.id', 'c.code']);
            foreach ($quiet as $q) {
                $items[] = $this->item('study:'.$q->id, 40, 'Study '.$q->code.' with AI', 'Ask questions about your course material and get answers with page references.',
                    '/student/study', 'Shown because your course material for '.$q->code.' is ready and you have not studied it with the assistant in the last two weeks.', 'STUDY');
            }
            $notes = DB::table('ai_lecture_notes as n')->join('ai_recordings as r', 'r.id', '=', 'n.recording_id')->join('student_enrollments as e', 'e.offering_id', '=', 'r.course_offering_id')
                ->where('e.student_id', $studentId)->where('n.status', 'PUBLISHED')->where('n.published_at', '>=', now()->subDays(14))->count();
            if ($notes > 0) $items[] = $this->item('notes', 50, $notes === 1 ? 'New lecture notes' : "$notes new lecture notes", 'Summaries, key points and revision notes from recent lectures.',
                '/student/lecture-notes', 'Shown because your tutors published lecture notes for your courses in the last two weeks.', 'STUDY');
        }

        $unread = DB::table('notifications')->where('user_id', $user->id)->whereNull('read_at')->where('channel', 'IN_APP')->count();
        if ($unread > 0) $items[] = $this->item('notices', 30, $unread === 1 ? '1 unread notice' : "$unread unread notices", 'Check the latest announcements and updates.',
            '/student/notifications', 'Shown because you have notices you have not opened yet.', 'INFO');

        return $items;
    }

    private function tutor(User $user): array
    {
        $items = [];
        $lecturerIds = DB::table('lecturers')->where('user_id', $user->id)->pluck('id');
        $offerings = DB::table('course_offering_lecturers')->whereIn('lecturer_id', $lecturerIds)->pluck('offering_id');
        $atRisk = DB::table('insight_predictions')->where('kind', 'COURSE_RISK')->where('level', 'HIGH')->whereIn('subject_id', $offerings)->count();
        if ($atRisk > 0) $items[] = $this->item('at-risk', 90, $atRisk === 1 ? '1 student may be struggling' : "$atRisk students may be struggling", 'See who, why, and record when you have reached out.',
            '/tutor/insights', 'Shown because the nightly check found students in your courses with low assessment, practice or activity signals. It is a prompt to help, not a judgement.', 'ALERT');
        $drafts = DB::table('ai_question_sets')->whereIn('course_offering_id', $offerings)->where('status', 'DRAFT')->count();
        if ($drafts > 0) $items[] = $this->item('quiz-drafts', 60, "$drafts quiz draft".($drafts === 1 ? '' : 's').' to review', 'AI-generated questions wait for your approval before students see them.',
            '/tutor/quiz-generator', 'Shown because generated quiz questions in your courses have not been reviewed yet.', 'TASK');
        $recordings = DB::table('ai_recordings')->whereIn('course_offering_id', $offerings)->where('status', 'REVIEW')->count();
        if ($recordings > 0) $items[] = $this->item('lecture-review', 55, "$recordings lecture note".($recordings === 1 ? '' : 's').' to review', 'Check and publish the AI lecture notes so students can use them.',
            '/tutor/lecture-review', 'Shown because lecture notes generated from your recordings are waiting for your review.', 'TASK');
        return $items;
    }

    private function staff(string $role): array
    {
        if (!in_array($role, ['super_admin', 'admin'], true)) return [];
        $items = [];
        $high = DB::table('insight_predictions')->where('level', 'HIGH')->whereIn('kind', ['DISENGAGEMENT', 'FEE_RISK'])->count();
        if ($high > 0) $items[] = $this->item('insights', 70, "$high student risk alert".($high === 1 ? '' : 's'), 'Students who may stop studying or fall behind on fees.',
            '/admin/configurations/insights', 'Shown because the nightly prediction run marked these students as high risk.', 'ALERT');
        $escalated = DB::table('ai_conversations')->where('status', 'ESCALATED')->count();
        if ($escalated > 0) $items[] = $this->item('escalations', 80, "$escalated student".($escalated === 1 ? '' : 's').' asked for a human', 'Reply to students the help assistant could not help.',
            '/admin/configurations/ai', 'Shown because these help conversations were escalated to staff.', 'TASK');
        return $items;
    }

    /**
     * Pages this user opens most, blended with what people in the same role
     * open most. The frontend shows only links in the user's own menu.
     */
    private function quickLinks(int $userId, string $role): array
    {
        $from = now()->subDays(30);
        $mine = DB::table('insight_events')->where('user_id', $userId)->where('type', 'PAGE_VIEW')->where('created_at', '>=', $from)
            ->groupBy('name')->selectRaw('name, COUNT(*) as n')->pluck('n', 'name');
        $peers = DB::table('insight_events')->where('role', $role)->where('type', 'PAGE_VIEW')->where('created_at', '>=', $from)
            ->groupBy('name')->selectRaw('name, COUNT(DISTINCT user_id) as n')->orderByDesc('n')->limit(30)->pluck('n', 'name');
        $mineTotal = max(1, $mine->sum()); $peersTop = max(1, (int) $peers->max());
        $scores = [];
        foreach ($mine as $path => $n) $scores[$path] = ['score' => 0.65 * $n / $mineTotal, 'why' => 'You open this often'];
        foreach ($peers as $path => $n) {
            $s = 0.35 * $n / $peersTop;
            if (isset($scores[$path])) $scores[$path]['score'] += $s;
            else $scores[$path] = ['score' => $s, 'why' => 'Popular with other '.str_replace('_', ' ', $role).'s'];
        }
        $scores = array_filter($scores, fn ($_, $path) => !preg_match('#/(dashboard)?$#', $path) && !str_contains($path, ':id'), ARRAY_FILTER_USE_BOTH);
        uasort($scores, fn ($a, $b) => $b['score'] <=> $a['score']);

        return array_map(fn ($path, $s) => ['href' => $path, 'why' => $s['why']], array_keys(array_slice($scores, 0, 8, true)), array_slice($scores, 0, 8, true));
    }
}
