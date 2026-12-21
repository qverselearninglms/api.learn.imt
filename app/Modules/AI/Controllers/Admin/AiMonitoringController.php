<?php

namespace App\Modules\AI\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\AI\Services\AiCall;
use App\Modules\AI\Services\AiGateway;
use App\Modules\Audit\Services\AuditService;
use App\Modules\AI\Jobs\GenerateQuizDraftJob;
use App\Modules\AI\Jobs\IngestMoodleCourseJob;
use App\Modules\AI\Jobs\TranscribeLectureJob;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Super-admin controls and request-only monitoring for AI features (2026-12-07). */
final class AiMonitoringController extends Controller
{
    public function controls(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $anthropic = config('ai.provider') === 'anthropic';
        return response()->json(['data' => [
            // Which service answers; never the key itself, only whether one is set.
            'provider' => [
                'name' => (string) config('ai.provider'), 'model' => $anthropic ? (string) config('ai.default_model') : (string) config('ai.openai.model'),
                'baseUrl' => $anthropic ? null : (string) config('ai.openai.base_url'),
                'keySet' => (bool) ($anthropic ? config('services.anthropic.key') : config('ai.openai.key')), 'enabled' => (bool) config('ai.enabled'),
            ],
            'global' => $this->decodeGlobal(DB::table('ai_global_settings')->first()),
            'features' => DB::table('ai_feature_settings')->orderBy('feature')->get()->map(fn ($row) => $this->decodeFeature($row)),
        ]]);
    }

    public function updateGlobal(Request $request, AuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $data = $request->validate([
            'kill_switch' => ['sometimes', 'boolean'], 'usd_to_ngn_rate' => ['sometimes', 'numeric', 'min:0'],
            'retention_days' => ['sometimes', 'integer', 'min:1', 'max:3650'],
            'allowed_roles' => ['sometimes', 'nullable', 'array'], 'allowed_roles.*' => ['string', 'max:32'],
            'pilot_scope' => ['sometimes', 'nullable', 'array'], 'pilot_scope.courses' => ['sometimes', 'array'], 'pilot_scope.courses.*' => ['integer'],
        ]);
        $row = DB::table('ai_global_settings')->first();
        $before = (array) $row;
        foreach (['allowed_roles', 'pilot_scope'] as $jsonField) {
            if (array_key_exists($jsonField, $data)) $data[$jsonField] = $data[$jsonField] === null ? null : json_encode($data[$jsonField], JSON_THROW_ON_ERROR);
        }
        DB::table('ai_global_settings')->where('id', $row->id)->update($data + ['updated_at' => now()]);
        $after = (array) DB::table('ai_global_settings')->where('id', $row->id)->first();
        $audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'AiGlobalSettings', 'entityId' => (int) $row->id, 'oldValues' => $before, 'newValues' => $after]);
        return $this->controls($request);
    }

    public function updateFeature(Request $request, string $feature, AuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        abort_unless(in_array($feature, ['SUPPORT', 'STUDY', 'TRANSCRIPT', 'QUIZ_GEN'], true), 404);
        $data = $request->validate([
            'enabled' => ['sometimes', 'boolean'], 'model' => ['sometimes', 'string', 'max:100'],
            'effort' => ['sometimes', 'in:low,medium,high'], 'max_output_tokens' => ['sometimes', 'integer', 'min:256', 'max:32000'],
            'daily_user_limit' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'monthly_budget_usd_micros' => ['sometimes', 'integer', 'min:0'],
            'alert_threshold_pct' => ['sometimes', 'integer', 'min:1', 'max:100'], 'hard_stop' => ['sometimes', 'boolean'],
        ]);
        $row = DB::table('ai_feature_settings')->where('feature', $feature)->first();
        $before = (array) $row;
        DB::table('ai_feature_settings')->where('feature', $feature)->update($data + ['updated_by' => $actor->id, 'updated_at' => now()]);
        $after = (array) DB::table('ai_feature_settings')->where('feature', $feature)->first();
        $audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'AiFeatureSettings', 'entityId' => (int) $row->id, 'oldValues' => $before, 'newValues' => $after]);
        return $this->controls($request);
    }

    public function overview(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $from = $request->date('from')?->startOfDay() ?? now()->startOfMonth();
        $to = $request->date('to')?->endOfDay() ?? now()->endOfDay();
        abort_if($from->gt($to) || $from->diffInDays($to) > 366, 422, 'Choose a date range of up to one year.');
        $base = DB::table('ai_requests')->whereBetween('created_at', [$from, $to]);
        $features = DB::table('ai_feature_settings')->get()->map(function ($setting) use ($from, $to) {
            $stats = DB::table('ai_requests')->where('feature', $setting->feature)->whereBetween('created_at', [$from, $to])
                ->selectRaw("COUNT(*) requests, COUNT(DISTINCT user_id) active_users, SUM(cost_usd_micros) cost_usd_micros, AVG(latency_ms) avg_latency_ms, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens, SUM(cache_read_tokens) cache_read_tokens, SUM(CASE WHEN status = 'ERROR' THEN 1 ELSE 0 END) errors, SUM(CASE WHEN status = 'REFUSAL' THEN 1 ELSE 0 END) refusals")->first();
            return ['feature' => $setting->feature, 'budget_usd_micros' => $setting->monthly_budget_usd_micros, 'stats' => $stats];
        });
        return response()->json(['data' => [
            'from' => $from->toDateString(), 'to' => $to->toDateString(), 'features' => $features,
            'daily' => (clone $base)->selectRaw('DATE(created_at) day, feature, COUNT(*) requests, SUM(cost_usd_micros) cost_usd_micros, SUM(input_tokens) input_tokens, SUM(output_tokens) output_tokens')->groupBy('day', 'feature')->orderBy('day')->get(),
            'requests' => (clone $base)->count(), 'cost_usd_micros' => (clone $base)->sum('cost_usd_micros'),
        ]]);
    }

    public function testConnection(Request $request, AiGateway $gateway): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $result = $gateway->run(new AiCall('ADMIN_TEST', $actor, [['role' => 'user', 'content' => 'Reply with the exact words: AI connection successful.']], 'This is a short administrator connection test. Do not include student data.'));
        return response()->json(['data' => ['status' => $result->status, 'message' => $result->message ?: $result->text, 'requestId' => $result->requestId, 'usage' => $result->usage]]);
    }

    public function quality(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $ratings = DB::table('ai_messages as m')->join('ai_conversations as c', 'c.id', '=', 'm.conversation_id')->whereNotNull('m.feedback')
            ->selectRaw('c.feature, m.feedback, COUNT(*) total')->groupBy('c.feature', 'm.feedback')->get();
        $errors = DB::table('ai_requests')->where('created_at', '>=', now()->subDays(30))->where('status', 'ERROR')->selectRaw('error_type, COUNT(*) total')->groupBy('error_type')->get();
        $refusals = DB::table('ai_requests')->where('created_at', '>=', now()->subDays(30))->where('status', 'REFUSAL')->selectRaw('refusal_category, COUNT(*) total')->groupBy('refusal_category')->get();
        return response()->json(['data' => ['ratings' => $ratings, 'errors' => $errors, 'refusals' => $refusals, 'escalations' => DB::table('ai_conversations')->where('status', 'ESCALATED')->count()]]);
    }

    /**
     * Conversations to look into (2026-12-09): escalated, rated unhelpful,
     * refused or failed first. No message text here; opening one asks for
     * a reason and is audited (SupportAssistantController::staffMessages).
     */
    public function conversations(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $data = $request->validate(['feature' => ['nullable', 'in:SUPPORT,STUDY'], 'filter' => ['nullable', 'in:ALL,ESCALATED,UNHELPFUL,PROBLEM'], 'search' => ['nullable', 'string', 'max:100']]);
        $q = DB::table('ai_conversations as c')->join('users as u', 'u.id', '=', 'c.user_id')
            ->leftJoin('course_offerings as o', 'o.id', '=', 'c.course_offering_id')->leftJoin('courses as co', 'co.id', '=', 'o.course_id')
            ->when($data['feature'] ?? null, fn ($w, $f) => $w->where('c.feature', $f))
            ->when(($data['filter'] ?? 'ALL') === 'ESCALATED', fn ($w) => $w->where('c.status', 'ESCALATED'))
            ->when(($data['filter'] ?? 'ALL') === 'UNHELPFUL', fn ($w) => $w->whereExists(fn ($e) => $e->from('ai_messages as m')->whereColumn('m.conversation_id', 'c.id')->where('m.feedback', 'DOWN')))
            ->when(($data['filter'] ?? 'ALL') === 'PROBLEM', fn ($w) => $w->whereExists(fn ($e) => $e->from('ai_requests as r')->whereColumn('r.conversation_id', 'c.id')->whereIn('r.status', ['REFUSAL', 'ERROR'])))
            ->when($data['search'] ?? null, fn ($w, $term) => $w->where(fn ($x) => $x->where('u.email', 'like', "%$term%")->orWhere('u.first_name', 'like', "%$term%")->orWhere('u.last_name', 'like', "%$term%")->orWhere('co.code', 'like', "%$term%")));
        $rows = $q->orderByDesc('c.last_message_at')->limit(100)->get([
            'c.id', 'c.feature', 'c.title', 'c.status', 'c.last_message_at', 'u.email', DB::raw("CONCAT(u.first_name, ' ', u.last_name) as name"), 'co.code as course_code',
            DB::raw('(SELECT COUNT(*) FROM ai_messages m WHERE m.conversation_id = c.id) as messages'),
            DB::raw("(SELECT COUNT(*) FROM ai_messages m WHERE m.conversation_id = c.id AND m.feedback = 'DOWN') as unhelpful"),
        ]);

        return response()->json(['data' => $rows]);
    }

    public function jobs(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        return response()->json(['data' => [
            'items' => DB::table('ai_jobs')->orderByDesc('id')->limit(100)->get(),
            'pending' => DB::table('jobs')->count(), 'failed' => DB::table('failed_jobs')->count(),
            'heartbeat' => DB::table('ai_worker_heartbeats')->where('worker', 'database-ai')->value('last_seen_at'),
            'needsAttention' => DB::table('ai_documents')->whereIn('status', ['FAILED', 'NEEDS_OCR'])->count(),
            'stuckRecordings' => DB::table('ai_recordings')->whereNotIn('status', ['PUBLISHED', 'FAILED'])->where('updated_at', '<', now()->subHours(2))->count(),
        ]]);
    }

    public function retryJob(Request $request, int $job): JsonResponse
    {
        $this->superAdmin($request);
        $record = DB::table('ai_jobs')->where('id', $job)->where('status', 'FAILED')->first(); abort_unless($record, 404);
        abort_if((int) $record->attempts >= 3, 422, 'This job reached its retry limit.');
        $next = DB::table('ai_jobs')->insertGetId(['type' => $record->type, 'subject_type' => $record->subject_type, 'subject_id' => $record->subject_id, 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]);
        match ($record->type) {
            'INGESTION' => IngestMoodleCourseJob::dispatch((int) $record->subject_id, (int) $next),
            'QUIZ_GENERATION' => GenerateQuizDraftJob::dispatch((int) $record->subject_id, (int) $next),
            'TRANSCRIPTION' => TranscribeLectureJob::dispatch((int) $record->subject_id, (int) $next),
            default => abort(422, 'This job type cannot be retried from the dashboard.'),
        };
        return response()->json(['data' => ['jobId' => $next, 'message' => 'A new retry job was queued.']]);
    }

    private function superAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $user->loadMissing('roles');
        abort_unless($user->roles->contains(fn ($role) => strtolower($role->name) === 'super_admin'), 403, 'Only a super admin can access AI monitoring.');
        return $user;
    }

    private function decodeGlobal(?object $row): ?array
    {
        if (!$row) return null;
        $values = (array) $row;
        $values['kill_switch'] = (bool) $values['kill_switch'];
        foreach (['allowed_roles', 'pilot_scope'] as $field) {
            $values[$field] = $values[$field] ? json_decode($values[$field], true) : null;
        }
        return $values;
    }

    private function decodeFeature(object $row): array
    {
        $values = (array) $row;
        $values['enabled'] = (bool) $values['enabled'];
        $values['hard_stop'] = (bool) $values['hard_stop'];
        foreach (['max_output_tokens', 'daily_user_limit', 'monthly_budget_usd_micros', 'alert_threshold_pct'] as $field) $values[$field] = (int) $values[$field];
        return $values;
    }
}
