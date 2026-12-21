<?php

namespace App\Modules\Insights\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Insights\Services\InsightEngine;
use App\Modules\Insights\Support\ModelCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Staff views of insights (2026-12-14): tutors see at-risk students in
 * their own courses (with reasons) and record follow-ups; the super admin
 * sees everything on the monitoring page and controls the settings.
 * A prediction is a prompt for a human to help, never an automatic action.
 */
final class StaffInsightsController extends Controller
{
    public function tutorAtRisk(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $offerings = DB::table('course_offering_lecturers')->whereIn('lecturer_id', DB::table('lecturers')->where('user_id', $user->id)->pluck('id'))->pluck('offering_id');
        abort_if($offerings->isEmpty() && !$this->isSuperAdmin($user), 403, 'Only tutors with assigned courses can see this.');

        return response()->json(['data' => $this->atRiskRows(['COURSE_RISK'], ['HIGH', 'MEDIUM'], $offerings->all())]);
    }

    public function act(Request $request, int $prediction): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['action' => ['required', 'in:CONTACTED,DISMISSED'], 'note' => ['nullable', 'string', 'max:500']]);
        $p = DB::table('insight_predictions')->where('id', $prediction)->first();
        abort_unless($p, 404);
        if (!$this->isSuperAdmin($user)) {
            $mine = $p->kind === 'COURSE_RISK' && DB::table('course_offering_lecturers')->where('offering_id', $p->subject_id)
                ->whereIn('lecturer_id', DB::table('lecturers')->where('user_id', $user->id)->pluck('id'))->exists();
            abort_unless($mine, 403, 'This student is not in your course.');
        }
        DB::table('insight_actions')->insert(['actor_id' => $user->id, 'user_id' => $p->user_id, 'prediction_id' => $p->id, 'action' => $data['action'], 'note' => $data['note'] ?? null, 'created_at' => now()]);

        return response()->json(['data' => ['saved' => true]]);
    }

    public function overview(Request $request, InsightEngine $engine): JsonResponse
    {
        $this->superAdmin($request);
        $from = now()->subDays(30)->startOfDay();
        $settings = $engine->settings();
        $models = DB::table('insight_models')->orderByDesc('id')->get()->groupBy('kind');

        return response()->json(['data' => [
            'settings' => $settings,
            'lastRun' => $settings->last_run_summary ? json_decode($settings->last_run_summary, true) : null,
            'activity' => DB::table('insight_events')->where('created_at', '>=', $from)->groupByRaw('DATE(created_at), role')
                ->selectRaw('DATE(created_at) as day, role, COUNT(*) as events, COUNT(DISTINCT user_id) as users')->orderBy('day')->get(),
            'activeUsers' => [
                'd7' => DB::table('insight_events')->where('created_at', '>=', now()->subDays(7))->groupBy('role')->selectRaw('role, COUNT(DISTINCT user_id) as n')->pluck('n', 'role'),
                'd30' => DB::table('insight_events')->where('created_at', '>=', $from)->groupBy('role')->selectRaw('role, COUNT(DISTINCT user_id) as n')->pluck('n', 'role'),
            ],
            'topPages' => DB::table('insight_events')->where('type', 'PAGE_VIEW')->where('created_at', '>=', $from)->groupBy('name', 'role')
                ->selectRaw('name, role, COUNT(*) as views, COUNT(DISTINCT user_id) as users')->orderByDesc('views')->limit(20)->get(),
            'topSearches' => DB::table('insight_events')->where('type', 'SEARCH')->where('created_at', '>=', $from)
                ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(meta, '$.q')) as q, COUNT(*) as n")->groupBy('q')->orderByDesc('n')->limit(15)->get(),
            'errors' => DB::table('insight_events')->where('type', 'ERROR')->where('created_at', '>=', $from)->groupBy('name')->selectRaw('name, COUNT(*) as n, COUNT(DISTINCT user_id) as users')->orderByDesc('n')->limit(10)->get(),
            'profiles' => ['total' => DB::table('insight_profiles')->count(), 'optedOut' => DB::table('insight_profiles')->where('personalization_enabled', false)->count(), 'withSummary' => DB::table('insight_profiles')->whereNotNull('summary')->count()],
            'predictions' => DB::table('insight_predictions')->groupBy('kind', 'level')->selectRaw('kind, level, COUNT(*) as n')->get(),
            'topReasons' => DB::table('insight_predictions')->whereIn('level', ['HIGH', 'MEDIUM'])->get(['kind', 'reasons'])
                ->flatMap(fn ($p) => array_map(fn ($r) => $p->kind.'|'.$r['text'], json_decode($p->reasons, true)))->countBy()->sortDesc()->take(10)
                ->map(fn ($n, $k) => ['kind' => explode('|', $k)[0], 'reason' => explode('|', $k, 2)[1], 'n' => $n])->values(),
            'models' => collect(ModelCatalog::all())->map(function ($def, $kind) use ($models) {
                $history = ($models[$kind] ?? collect())->take(6)->map(fn ($m) => ['version' => $m->version, 'status' => $m->status, 'source' => $m->source, 'trainedAt' => $m->trained_at,
                    'metrics' => json_decode((string) $m->metrics, true), 'weights' => json_decode($m->weights, true)])->values();
                $rows = DB::table('insight_training_rows')->where('kind', $kind)->selectRaw('COUNT(*) as total, SUM(label IS NOT NULL) as labelled, SUM(label = 1) as positives')->first();
                return ['kind' => $kind, 'title' => $def['title'], 'question' => $def['question'], 'learnsFrom' => $def['label'], 'audience' => $def['audience'],
                    'inputs' => collect($def['features'])->map(fn ($f, $name) => ['name' => $name, 'label' => $f['label'], 'startingWeight' => $f['weight']])->values(),
                    'history' => $history, 'trainingRows' => ['total' => (int) $rows->total, 'labelled' => (int) $rows->labelled, 'positives' => (int) $rows->positives]];
            })->values(),
            'followUps' => DB::table('insight_actions')->whereIn('action', ['CONTACTED', 'DISMISSED'])->where('created_at', '>=', $from)->groupBy('action')->selectRaw('action, COUNT(*) as n')->pluck('n', 'action'),
            'feedback' => DB::table('insight_actions')->whereIn('action', ['HELPFUL', 'NOT_HELPFUL', 'OPENED'])->where('created_at', '>=', $from)->groupBy('action')->selectRaw('action, COUNT(*) as n')->pluck('n', 'action'),
        ]]);
    }

    public function atRisk(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $data = $request->validate(['kind' => ['nullable', 'in:'.implode(',', ModelCatalog::KINDS)], 'level' => ['nullable', 'in:HIGH,MEDIUM,LOW']]);

        return response()->json(['data' => $this->atRiskRows($data['kind'] ?? null ? [$data['kind']] : ModelCatalog::KINDS, $data['level'] ?? null ? [$data['level']] : ['HIGH', 'MEDIUM'], null)]);
    }

    public function updateSettings(Request $request, AuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $data = $request->validate([
            'tracking_enabled' => ['sometimes', 'boolean'], 'predictions_enabled' => ['sometimes', 'boolean'],
            'ai_personalization_enabled' => ['sometimes', 'boolean'], 'auto_learning_enabled' => ['sometimes', 'boolean'],
            'event_retention_days' => ['sometimes', 'integer', 'min:30', 'max:1095'], 'min_training_rows' => ['sometimes', 'integer', 'min:50', 'max:100000'],
        ]);
        $before = (array) DB::table('insight_settings')->first();
        DB::table('insight_settings')->update($data + ['updated_at' => now()]);
        $audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'InsightSettings', 'entityId' => (int) ($before['id'] ?? 1), 'oldValues' => array_intersect_key($before, $data), 'newValues' => $data]);

        return response()->json(['data' => DB::table('insight_settings')->first()]);
    }

    public function run(Request $request, InsightEngine $engine): JsonResponse
    {
        $this->superAdmin($request);
        set_time_limit(600);

        return response()->json(['data' => $engine->run()]);
    }

    private function atRiskRows(array $kinds, array $levels, ?array $offerings): array
    {
        $rows = DB::table('insight_predictions as p')->join('users as u', 'u.id', '=', 'p.user_id')->leftJoin('students as s', 's.user_id', '=', 'p.user_id')
            ->leftJoin('course_offerings as o', fn ($j) => $j->on('o.id', '=', 'p.subject_id')->where('p.kind', '=', 'COURSE_RISK'))
            ->leftJoin('courses as c', 'c.id', '=', 'o.course_id')
            ->whereIn('p.kind', $kinds)->whereIn('p.level', $levels)->when($offerings !== null, fn ($q) => $q->whereIn('p.subject_id', $offerings ?: [0]))
            ->orderByDesc('p.score')->limit(300)
            ->get(['p.id', 'p.kind', 'p.level', 'p.score', 'p.reasons', 'p.model_version', 'p.computed_at', 'p.user_id', 'u.first_name', 'u.last_name', 'u.email', 's.matric_number', 'c.code as course_code']);
        $last = DB::table('insight_actions')->whereIn('prediction_id', $rows->pluck('id'))->orderBy('id')->get()->keyBy('prediction_id');

        return $rows->map(fn ($r) => ['id' => $r->id, 'kind' => $r->kind, 'level' => $r->level, 'score' => (float) $r->score, 'reasons' => json_decode($r->reasons, true),
            'modelVersion' => $r->model_version, 'computedAt' => $r->computed_at, 'student' => ['userId' => $r->user_id, 'name' => trim($r->first_name.' '.$r->last_name), 'email' => $r->email, 'matric' => $r->matric_number],
            'courseCode' => $r->course_code, 'followUp' => isset($last[$r->id]) ? ['action' => $last[$r->id]->action, 'note' => $last[$r->id]->note, 'at' => $last[$r->id]->created_at] : null])->all();
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        return $user;
    }

    private function isSuperAdmin(User $user): bool
    {
        $user->loadMissing('roles');
        return $user->roles->contains(fn ($role) => strtolower($role->name) === 'super_admin');
    }

    private function superAdmin(Request $request): User
    {
        $user = $this->user($request);
        abort_unless($this->isSuperAdmin($user), 403, 'Only a super admin can access insights monitoring.');
        return $user;
    }
}
