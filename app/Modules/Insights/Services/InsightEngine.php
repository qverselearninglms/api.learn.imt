<?php

namespace App\Modules\Insights\Services;

use App\Modules\Insights\Support\ModelCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The nightly learning loop (2026-12-14):
 *   1. drop usage events older than the retention period;
 *   2. build a profile for every user (what they use, when, how they learn);
 *   3. score every active student (course risk, disengagement, fee risk)
 *      with reasons, using the ACTIVE model of each kind;
 *   4. once a week, save today's inputs as training snapshots;
 *   5. label old snapshots with what really happened (result published,
 *      student went quiet, fees still unpaid);
 *   6. retrain on the labelled snapshots and promote a model only if it
 *      predicts better than the current one.
 * Steps 4-6 are what make it more accurate every term.
 */
final class InsightEngine
{
    private const ROLE_PRIORITY = ['super_admin', 'admin', 'director', 'dean', 'hod', 'bursary', 'tutor', 'staff', 'student', 'applicant', 'guest'];

    public function __construct(private readonly FeatureBuilder $features, private readonly ExplainableModel $model) {}

    public function settings(): object
    {
        return DB::table('insight_settings')->first() ?? (object) ['tracking_enabled' => true, 'predictions_enabled' => true, 'ai_personalization_enabled' => true, 'auto_learning_enabled' => true, 'event_retention_days' => 365, 'min_training_rows' => 200];
    }

    /** @return array<string, mixed> what happened, for the monitoring page */
    public function run(?Carbon $now = null): array
    {
        $now ??= now();
        $settings = $this->settings();
        $started = microtime(true);
        $summary = ['ran_at' => $now->toDateTimeString()];

        $summary['events_pruned'] = DB::table('insight_events')->where('created_at', '<', $now->copy()->subDays((int) $settings->event_retention_days))->delete();

        $roles = $this->primaryRoles();
        $this->features->at($now)->loadActivity(array_keys($roles));
        $students = $this->features->activeStudents();
        $studentUserIds = $students->pluck('user_id')->map(fn ($id) => (int) $id)->all();

        $predictions = $settings->predictions_enabled ? $this->predict($students, $now) : ['course' => [], 'counts' => []];
        $summary['predictions'] = $predictions['counts'];
        $summary['profiles'] = $this->buildProfiles($roles, $students, $predictions['course'], $now);

        if ($settings->predictions_enabled) {
            $summary['snapshots'] = $this->snapshot($now);
            $summary['labelled'] = $this->label($now);
            $summary['training'] = [];
            if ($settings->auto_learning_enabled) {
                foreach (ModelCatalog::KINDS as $kind) $summary['training'][$kind] = $this->model->train($kind, (int) $settings->min_training_rows);
            }
        }
        $summary['students'] = count($studentUserIds);
        $summary['seconds'] = round(microtime(true) - $started, 1);
        DB::table('insight_settings')->update(['last_run_at' => $now, 'last_run_summary' => json_encode($summary), 'updated_at' => now()]);

        return $summary;
    }

    /**
     * The role the user is acting as (2026-12-21): the portal sends the role
     * the user switched into as X-Active-Role; it counts only if the user
     * really holds it, otherwise their most senior role is used.
     */
    public function activeRole(\Illuminate\Http\Request $request, \App\Models\User $user): string
    {
        $wanted = strtolower(trim((string) $request->header('X-Active-Role')));
        if ($wanted !== '') {
            $user->loadMissing('roles');
            if ($user->roles->contains(fn ($r) => strtolower($r->name) === $wanted)) return $wanted;
        }
        return $this->primaryRoles()[$user->id] ?? 'guest';
    }

    /** @return array<int, string> user id => their main role */
    public function primaryRoles(): array
    {
        $rows = DB::table('user_roles as ur')->join('roles as r', 'r.id', '=', 'ur.role_id')->join('users as u', 'u.id', '=', 'ur.user_id')
            ->where('u.is_active', true)->whereNull('u.deleted_at')->get(['ur.user_id', 'r.name']);
        $out = [];
        foreach ($rows as $r) {
            $name = strtolower($r->name);
            $current = $out[(int) $r->user_id] ?? null;
            $rank = array_search($name, self::ROLE_PRIORITY, true);
            if ($current === null || ($rank !== false && $rank < (array_search($current, self::ROLE_PRIORITY, true) ?: 99))) $out[(int) $r->user_id] = $name;
        }
        return $out;
    }

    /** Current inputs for every kind, keyed "kind|userId|subjectId". */
    public function currentInputs($students): array
    {
        $studentIds = $students->pluck('id')->all();
        $userIds = $students->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        $carry = $this->features->carryovers($studentIds);
        $enrolments = $this->features->activeEnrolments($studentIds);
        $ranks = $this->features->caRanks($enrolments);
        $practice = $this->features->practice($userIds);
        $courseActivity = $this->features->courseActivity($userIds);
        $fees = $this->features->fees($userIds);
        $late = $this->features->lateHistory($userIds);
        $byStudent = $students->keyBy('id');

        $inputs = [];
        foreach ($students as $s) {
            $act = $this->features->activityFeatures((int) $s->user_id);
            $gpa = $this->features->gpaShare($s->current_cgpa !== null ? (float) $s->current_cgpa : null);
            $fee = $fees[(int) $s->user_id] ?? null;
            $inputs['DISENGAGEMENT|'.$s->user_id.'|0'] = ['days_inactive' => $act['days_inactive'], 'active_days' => $act['active_days'], 'activity_drop' => $act['activity_drop'],
                'fees_outstanding' => $fee && $fee['outstanding'] > 0 ? 1.0 : 0.0, 'prior_gpa' => $gpa];
            if ($fee && $fee['outstanding'] > 0) {
                $inputs['FEE_RISK|'.$s->user_id.'|0'] = ['outstanding_ratio' => $fee['total'] > 0 ? min(1.0, $fee['outstanding'] / $fee['total']) : 1.0,
                    'overdue' => min(1.0, $fee['overdue_days'] / 60), 'late_history' => $late[(int) $s->user_id] ?? 0.3, 'days_inactive' => $act['days_inactive'],
                    '_invoice_ids' => $fee['invoice_ids']];
            }
        }
        foreach ($enrolments as $e) {
            $s = $byStudent[$e->student_id] ?? null;
            if (!$s) continue;
            $key = $s->user_id.':'.$e->offering_id;
            $p = $practice[$key] ?? null;
            $act = $this->features->activityFeatures((int) $s->user_id);
            $inputs['COURSE_RISK|'.$s->user_id.'|'.$e->offering_id] = [
                'ca_rank' => $ranks[$e->student_id.':'.$e->course_id.':'.$e->semester_id] ?? 0.5,
                'practice_avg' => $p ? $p['avg'] : 0.6, 'practice_none' => $p ? 0.0 : 1.0,
                'course_activity' => min(1.0, ($courseActivity[$key] ?? 0) / 10), 'days_inactive' => $act['days_inactive'],
                'prior_gpa' => $this->features->gpaShare($s->current_cgpa !== null ? (float) $s->current_cgpa : null),
                'carryover' => min(1.0, ($carry[(int) $e->student_id] ?? 0) / 12),
                '_course' => ['code' => $e->code, 'title' => $e->title, 'course_id' => (int) $e->course_id, 'semester_id' => (int) $e->semester_id, 'student_id' => (int) $e->student_id, 'practice_attempts' => $p['attempts'] ?? 0],
            ];
        }
        return $inputs;
    }

    private function predict($students, Carbon $now): array
    {
        $counts = []; $course = [];
        foreach (array_chunk($students->all(), 500) as $chunk) {
            foreach ($this->currentInputs(collect($chunk)) as $key => $inputs) {
                [$kind, $userId, $subject] = explode('|', $key);
                $scored = $this->model->score($kind, $inputs);
                DB::table('insight_predictions')->updateOrInsert(['user_id' => (int) $userId, 'kind' => $kind, 'subject_id' => (int) $subject], [
                    'score' => $scored['score'], 'level' => $scored['level'], 'reasons' => json_encode($scored['reasons']),
                    'features' => json_encode($inputs), 'model_version' => $scored['version'], 'computed_at' => $now,
                ]);
                $counts[$kind][$scored['level']] = ($counts[$kind][$scored['level']] ?? 0) + 1;
                if ($kind === 'COURSE_RISK') $course[(int) $userId][] = ['offering_id' => (int) $subject, 'code' => $inputs['_course']['code'], 'level' => $scored['level'], 'practice_avg' => $inputs['practice_none'] ? null : round($inputs['practice_avg'] * 100)];
            }
        }
        // Anything not re-scored this run (course dropped, fees paid, student left) is no longer current.
        DB::table('insight_predictions')->where('computed_at', '<', $now)->delete();

        return ['course' => $course, 'counts' => $counts];
    }

    private function buildProfiles(array $roles, $students, array $courseRisk, Carbon $now): int
    {
        $from = $now->copy()->subDays(30);
        $topPages = DB::table('insight_events')->where('type', 'PAGE_VIEW')->where('created_at', '>=', $from)->groupBy('user_id', 'name')
            ->selectRaw('user_id, name, COUNT(*) as n')->orderByDesc('n')->get()->groupBy('user_id');
        $hours = DB::table('insight_events')->where('created_at', '>=', $from)->groupBy('user_id')
            ->selectRaw('user_id, SUM(HOUR(created_at) BETWEEN 5 AND 11) as morning, SUM(HOUR(created_at) BETWEEN 12 AND 16) as afternoon, SUM(HOUR(created_at) BETWEEN 17 AND 21) as evening, SUM(HOUR(created_at) >= 22 OR HOUR(created_at) < 5) as night')
            ->get()->keyBy('user_id');
        $ai = DB::table('ai_requests')->where('created_at', '>=', $from)->where('status', 'OK')->groupBy('user_id', 'feature')->selectRaw('user_id, feature, COUNT(*) as n')->get()->groupBy('user_id');
        $practiceCounts = DB::table('ai_practice_attempts')->where('created_at', '>=', $from)->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $notesViews = DB::table('insight_events')->where('type', 'PAGE_VIEW')->where('name', 'like', '%lecture-notes%')->where('created_at', '>=', $from)->groupBy('user_id')->selectRaw('user_id, COUNT(*) as n')->pluck('n', 'user_id');
        $byUser = $students->keyBy('user_id');
        $programs = DB::table('programs')->pluck('name', 'id');
        $levels = DB::table('levels')->pluck('name', 'id');
        $optOut = DB::table('insight_profiles')->where('personalization_enabled', false)->pluck('user_id')->flip();

        $count = 0;
        foreach ($roles as $userId => $role) {
            $act = $this->features->activityFeatures($userId);
            $h = $hours[$userId] ?? null;
            $studyTime = null;
            if ($h) { $buckets = ['mornings' => $h->morning, 'afternoons' => $h->afternoon, 'evenings' => $h->evening, 'late at night' => $h->night]; arsort($buckets); $studyTime = (int) reset($buckets) > 0 ? array_key_first($buckets) : null; }
            $features = ['role' => $role, 'active_days_30' => $act['active_days_raw'], 'last_active' => $act['last_active'],
                'top_pages' => ($topPages[$userId] ?? collect())->take(5)->map(fn ($p) => ['path' => $p->name, 'views' => (int) $p->n])->values()->all(),
                'usual_time' => $studyTime, 'ai_use_30d' => ($ai[$userId] ?? collect())->mapWithKeys(fn ($r) => [$r->feature => (int) $r->n])->all()];
            $summary = null;
            if ($role === 'student' && ($s = $byUser[$userId] ?? null)) {
                $courses = $courseRisk[$userId] ?? [];
                $weak = array_values(array_filter($courses, fn ($c) => $c['level'] === 'HIGH' || ($c['practice_avg'] !== null && $c['practice_avg'] < 50)));
                $strong = array_values(array_filter($courses, fn ($c) => $c['practice_avg'] !== null && $c['practice_avg'] >= 70));
                $ways = ['practice tests' => (int) ($practiceCounts[$userId] ?? 0), 'asking the study assistant' => (int) ($features['ai_use_30d']['STUDY'] ?? 0), 'reading lecture notes' => (int) ($notesViews[$userId] ?? 0)];
                arsort($ways);
                $features += ['programme' => $programs[$s->program_id] ?? null, 'level' => $levels[$s->current_level_id] ?? null, 'cgpa' => $s->current_cgpa !== null ? (float) $s->current_cgpa : null,
                    'courses' => count($courses), 'weak_courses' => array_map(fn ($c) => ['code' => $c['code'], 'practice_avg' => $c['practice_avg']], $weak),
                    'strong_courses' => array_map(fn ($c) => $c['code'], $strong), 'learns_by' => reset($ways) > 0 ? array_key_first($ways) : null];
                $summary = $this->studentSummary($features);
            }
            DB::table('insight_profiles')->updateOrInsert(['user_id' => $userId], [
                'role' => $role, 'features' => json_encode($features), 'summary' => $summary, 'computed_at' => $now, 'updated_at' => now(),
                'personalization_enabled' => !isset($optOut[$userId]),
            ]);
            $count++;
        }
        return $count;
    }

    /** The short, non-identifying text the AI assistants may see. */
    private function studentSummary(array $f): string
    {
        $parts = [];
        if ($f['programme']) $parts[] = 'Programme: '.$f['programme'].($f['level'] ? " ({$f['level']} level)" : '').'.';
        if ($f['cgpa'] !== null) $parts[] = 'CGPA: '.number_format($f['cgpa'], 2).' out of '.config('insights.gpa_scale', 5).'.';
        if ($f['weak_courses']) $parts[] = 'Courses that need more support: '.implode(', ', array_map(fn ($c) => $c['code'].($c['practice_avg'] !== null ? " (practice average {$c['practice_avg']}%)" : ''), $f['weak_courses'])).'.';
        if ($f['strong_courses']) $parts[] = 'Doing well in: '.implode(', ', $f['strong_courses']).'.';
        if ($f['learns_by']) $parts[] = 'Uses '.$f['learns_by'].' most.';
        if ($f['usual_time']) $parts[] = 'Usually studies in the '.$f['usual_time'].'.';
        return implode(' ', $parts);
    }

    /** Weekly copies of today's inputs; these become training data once the outcome is known. */
    private function snapshot(Carbon $now): int
    {
        $count = 0;
        foreach (ModelCatalog::KINDS as $kind) {
            $last = DB::table('insight_training_rows')->where('kind', $kind)->max('snapshot_on');
            if ($last && Carbon::parse($last)->gt($now->copy()->subDays(7))) continue;
            DB::table('insight_predictions')->where('kind', $kind)->orderBy('id')->chunk(1000, function ($rows) use ($kind, $now, &$count) {
                $count += DB::table('insight_training_rows')->insertOrIgnore($rows->map(fn ($p) => ['kind' => $kind, 'user_id' => $p->user_id, 'subject_id' => $p->subject_id, 'features' => $p->features, 'snapshot_on' => $now->toDateString()])->all());
            });
        }
        return $count;
    }

    /** Fill in what really happened for snapshots whose outcome is now known. */
    private function label(Carbon $now): array
    {
        $done = ['COURSE_RISK' => 0, 'DISENGAGEMENT' => 0, 'FEE_RISK' => 0];
        // Course: the result for that course and semester has been published.
        DB::table('insight_training_rows')->where('kind', 'COURSE_RISK')->whereNull('label')->orderBy('id')->chunk(1000, function ($rows) use (&$done, $now) {
            foreach ($rows as $r) {
                $c = json_decode($r->features, true)['_course'] ?? null;
                if (!$c) continue;
                $g = DB::table('grades')->where('student_id', $c['student_id'])->where('course_id', $c['course_id'])->where('semester_id', $c['semester_id'])->whereNotNull('published_at')->first(['grade_point']);
                if ($g) { DB::table('insight_training_rows')->where('id', $r->id)->update(['label' => (float) $g->grade_point <= 0 ? 1 : 0, 'labelled_at' => $now]); $done['COURSE_RISK']++; }
            }
        });
        // Disengagement: 30 days have passed; was the student active at all in them?
        DB::table('insight_training_rows')->where('kind', 'DISENGAGEMENT')->whereNull('label')->where('snapshot_on', '<=', $now->copy()->subDays(30)->toDateString())->orderBy('id')->chunk(1000, function ($rows) use (&$done, $now) {
            foreach ($rows as $r) {
                $from = Carbon::parse($r->snapshot_on)->addDay(); $to = Carbon::parse($r->snapshot_on)->addDays(30)->endOfDay();
                $active = DB::table('insight_events')->where('user_id', $r->user_id)->whereBetween('created_at', [$from, $to])->exists()
                    || DB::table('ai_requests')->where('user_id', $r->user_id)->whereBetween('created_at', [$from, $to])->exists()
                    || DB::table('users')->where('id', $r->user_id)->whereBetween('last_login_at', [$from, $to])->exists();
                DB::table('insight_training_rows')->where('id', $r->id)->update(['label' => $active ? 0 : 1, 'labelled_at' => $now]); $done['DISENGAGEMENT']++;
            }
        });
        // Fees: 45 days later, are those invoices still owed?
        DB::table('insight_training_rows')->where('kind', 'FEE_RISK')->whereNull('label')->where('snapshot_on', '<=', $now->copy()->subDays(45)->toDateString())->orderBy('id')->chunk(1000, function ($rows) use (&$done, $now) {
            foreach ($rows as $r) {
                $ids = json_decode($r->features, true)['_invoice_ids'] ?? [];
                $owed = $ids && DB::table('invoices')->whereIn('id', $ids)->whereIn('status', ['PENDING', 'PARTIALLY_PAID', 'OVERDUE'])->exists();
                DB::table('insight_training_rows')->where('id', $r->id)->update(['label' => $owed ? 1 : 0, 'labelled_at' => $now]); $done['FEE_RISK']++;
            }
        });
        return $done;
    }
}
