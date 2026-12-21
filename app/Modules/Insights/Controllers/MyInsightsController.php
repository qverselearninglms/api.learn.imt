<?php

namespace App\Modules\Insights\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Insights\Services\InsightEngine;
use App\Modules\Insights\Services\Recommendations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The signed-in user's side of insights (2026-12-14): send usage events,
 * see "For you" with reasons, see what the system knows about them, turn
 * personalisation off, or clear their data. Works for every role.
 */
final class MyInsightsController extends Controller
{
    private const TYPES = ['PAGE_VIEW', 'CLICK', 'SEARCH', 'ACTION', 'ERROR'];

    public function events(Request $request, InsightEngine $engine): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate([
            'sessionKey' => ['nullable', 'string', 'max:40'],
            'events' => ['required', 'array', 'max:50'],
            'events.*.type' => ['required', 'in:'.implode(',', self::TYPES)],
            'events.*.name' => ['required', 'string', 'max:300'],
            'events.*.courseOfferingId' => ['nullable', 'integer'],
            'events.*.meta' => ['nullable', 'array', 'max:6'],
            'events.*.at' => ['nullable', 'date'],
        ]);
        $settings = $engine->settings();
        $optedOut = DB::table('insight_profiles')->where('user_id', $user->id)->where('personalization_enabled', false)->exists();
        if (!$settings->tracking_enabled || $optedOut) return response()->json(['data' => ['stored' => 0]]);

        $role = $engine->activeRole($request, $user);
        $rows = [];
        foreach ($data['events'] as $e) {
            $at = isset($e['at']) ? \Illuminate\Support\Carbon::parse($e['at']) : now();
            if ($at->gt(now()->addMinute()) || $at->lt(now()->subDay())) $at = now();
            $meta = [];
            foreach (array_slice($e['meta'] ?? [], 0, 6, true) as $k => $v) {
                if (is_scalar($v) && preg_match('/^[a-zA-Z_]{1,30}$/', (string) $k)) $meta[$k] = mb_substr((string) $v, 0, 80);
            }
            $rows[] = ['user_id' => $user->id, 'role' => $role, 'type' => $e['type'], 'name' => self::normalise($e['name']),
                'course_offering_id' => $e['courseOfferingId'] ?? null, 'meta' => $meta ? json_encode($meta) : null,
                'session_key' => $data['sessionKey'] ?? null, 'created_at' => $at];
        }
        DB::table('insight_events')->insert($rows);

        return response()->json(['data' => ['stored' => count($rows)]]);
    }

    /** Paths only: no query strings, ids collapsed so "/x/42" and "/x/43" count as one page. */
    public static function normalise(string $name): string
    {
        $name = strtok($name, '?#') ?: $name;
        $name = preg_replace('#/\d+(?=/|$)#', '/:id', $name) ?? $name;
        $name = preg_replace('#/[0-9a-f]{8}-[0-9a-f-]{27,}(?=/|$)#i', '/:id', $name) ?? $name;
        return mb_substr($name, 0, 160);
    }

    public function show(Request $request, Recommendations $recommendations, InsightEngine $engine): JsonResponse
    {
        $user = $this->user($request);
        $profile = DB::table('insight_profiles')->where('user_id', $user->id)->first();
        $settings = $engine->settings();
        $enabled = (bool) ($profile->personalization_enabled ?? true);
        $forYou = $enabled ? $recommendations->for($user, $engine->activeRole($request, $user)) : ['role' => null, 'items' => [], 'quickLinks' => []];
        $features = $profile ? json_decode($profile->features, true) : [];

        return response()->json(['data' => $forYou + [
            'personalization' => ['enabled' => $enabled, 'trackingEnabled' => (bool) $settings->tracking_enabled, 'aiUsesProfile' => (bool) $settings->ai_personalization_enabled],
            'profile' => [
                'summary' => $profile->summary ?? null,
                'computedAt' => $profile->computed_at ?? null,
                'activeDays30' => $features['active_days_30'] ?? null,
                'usualTime' => $features['usual_time'] ?? null,
                'learnsBy' => $features['learns_by'] ?? null,
                'topPages' => $features['top_pages'] ?? [],
                'weakCourses' => $features['weak_courses'] ?? [],
                'strongCourses' => $features['strong_courses'] ?? [],
                'eventsStored' => DB::table('insight_events')->where('user_id', $user->id)->count(),
            ],
        ]]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['personalization' => ['required', 'boolean']]);
        $updated = DB::table('insight_profiles')->where('user_id', $user->id)->update(['personalization_enabled' => $data['personalization'], 'updated_at' => now()]);
        if (!$updated && !DB::table('insight_profiles')->where('user_id', $user->id)->exists()) {
            DB::table('insight_profiles')->insert(['user_id' => $user->id, 'features' => '{}', 'personalization_enabled' => $data['personalization'], 'created_at' => now(), 'updated_at' => now()]);
        }

        return response()->json(['data' => ['personalization' => $data['personalization']]]);
    }

    /** "Forget me": usage history, profile, predictions and unlabelled snapshots. */
    public function clear(Request $request): JsonResponse
    {
        $user = $this->user($request);
        DB::transaction(function () use ($user) {
            DB::table('insight_events')->where('user_id', $user->id)->delete();
            DB::table('insight_predictions')->where('user_id', $user->id)->delete();
            DB::table('insight_training_rows')->where('user_id', $user->id)->delete();
            DB::table('insight_profiles')->where('user_id', $user->id)->update(['features' => '{}', 'summary' => null, 'updated_at' => now()]);
        });

        return response()->json(['data' => ['message' => 'Your usage history and profile have been cleared.']]);
    }

    public function feedback(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['key' => ['required', 'string', 'max:60'], 'action' => ['required', 'in:HELPFUL,NOT_HELPFUL,OPENED']]);
        DB::table('insight_actions')->insert(['actor_id' => $user->id, 'user_id' => $user->id, 'target' => $data['key'], 'action' => $data['action'], 'created_at' => now()]);

        return response()->json(['data' => ['saved' => true]]);
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        return $user;
    }
}
