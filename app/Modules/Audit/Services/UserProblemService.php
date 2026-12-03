<?php

namespace App\Modules\Audit\Services;

use App\Models\User;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Student problems (2026-11-19): failed requests by students and applicants,
 * shown to admins, who can escalate one to the super admins (notified) or
 * mark it handled.
 */
final class UserProblemService
{
    public const LEARNER_ROLES = ['student', 'applicant'];

    public const STATES = ['OPEN', 'ESCALATED', 'RESOLVED'];

    /** What the person was doing, from the API path (first match wins). */
    private const ACTIONS = [
        ['POST', '#^api/v1/auth/login$#', 'Signing in'],
        ['POST', '#^api/v1/auth/register$#', 'Creating an account'],
        ['POST', '#^api/v1/auth/(forgot|reset)-password$#', 'Resetting the password'],
        ['*', '#^api/v1/admissions/applications(/\d+)?$#', 'Submitting the application form'],
        ['*', '#^api/v1/admissions/applications/\d+/documents#', 'Uploading application documents'],
        ['POST', '#^api/v1/admission/me/stages/([^/]+)/payments/initiate$#', 'Starting a payment ($1)'],
        ['*', '#^api/v1/admission/me/stages/([^/]+)/documents#', 'Uploading documents ($1)'],
        ['POST', '#^api/v1/admission/me/stages/([^/]+)/acknowledge$#', 'Completing an admission stage ($1)'],
        ['*', '#^api/v1/admission/(major-)?program-choice$#', 'Choosing a programme'],
        ['*', '#^api/v1/admissions/\d+/(accept|decline)$#', 'Accepting or declining the admission offer'],
        ['*', '#^api/v1/fees/payments/[^/]+/(verify|status)#', 'Checking a payment'],
        ['*', '#^api/v1/fees/.*(initiate|pay)#', 'Starting a payment'],
        ['*', '#^api/v1/fees#', 'Fees and payments'],
        ['*', '#^api/v1/enrollments#', 'Course registration'],
        ['*', '#^api/v1/documents#', 'Uploading a document'],
        ['*', '#^api/v1/users/me#', 'Updating the profile'],
    ];

    public function __construct(private readonly NotificationService $notifications, private readonly StaffAlertService $alerts)
    {
    }

    /** Called for every API response; never throws. */
    public function capture(Request $request, Response $response): void
    {
        try {
            $status = $response->getStatusCode();
            $path = ltrim($request->path(), '/');
            $isLogin = $path === 'api/v1/auth/login';
            if (! ($status >= 500 || in_array($status, [403, 409, 422, 429], true) || ($isLogin && $status === 401))) {
                return;
            }
            if (str_starts_with($path, 'api/v1/fees/payments/webhook') || str_contains($path, '/callback')) {
                return;   // gateways, not people
            }

            $user = null;
            try {
                $user = auth('api')->user();
            } catch (Throwable) {
            }
            // Sign-in sends emailOrUsername; never anything else from the body.
            $typed = $request->input('emailOrUsername', $request->input('email'));
            $email = $user?->email ?? (is_string($typed) && trim($typed) !== '' ? mb_substr(trim($typed), 0, 255) : null);
            if ($user === null && $email !== null) {
                $user = User::query()->where('email', $email)->orWhere('username', $email)->first();
                $email = $user?->email ?? $email;
            }
            $roles = $user !== null ? DB::table('user_roles')->join('roles', 'roles.id', '=', 'user_roles.role_id')->where('user_roles.user_id', $user->id)->pluck('roles.name')->all() : [];
            $learner = array_values(array_intersect($roles, self::LEARNER_ROLES));

            [$message, $errors] = $this->readBody($response);
            if ($status >= 500 && is_string($cause = $request->attributes->get('problem_exception'))) {
                $message = $cause;   // what actually broke (admins only)
            }
            $action = $this->action($request->method(), $path);

            // A server error is never the person's fault: tell the admins and
            // super admins, whoever hit it (once per 30 min per error).
            if ($status >= 500) {
                $who = $user !== null ? trim("{$user->first_name} {$user->last_name}") . " ({$user->email}" . ($roles !== [] ? ', ' . implode('/', $roles) : '') . ')' : ($email ?? 'someone not signed in');
                $this->alerts->alert(
                    "5xx|{$request->method()}|" . preg_replace('#/\d+#', '/{id}', $path) . "|$message",
                    "Server error: $action failed",
                    "$action failed with a server error for $who.\nError: " . ($message ?: "HTTP $status") . "\nRequest: {$request->method()} /$path\n"
                        . ($learner !== [] ? 'See Auditing > Student Problems.' : 'The same error is not repeated here for '.StaffAlertService::THROTTLE_MINUTES.' minutes.'),
                );
            }

            // Staff and admins are left out; a failed sign-in by an unknown email is kept (often a student who lost their account).
            if ($user !== null ? $learner === [] : ! ($isLogin || str_starts_with($path, 'api/v1/auth/'))) {
                return;
            }
            $recent = DB::table('user_problem_events')
                ->where('state', '!=', 'RESOLVED')
                ->where('method', $request->method())->where('path', mb_substr($path, 0, 255))->where('status', $status)
                ->where(fn ($q) => $message === null ? $q->whereNull('message') : $q->where('message', $message))
                ->where(fn ($q) => $user !== null ? $q->where('user_id', $user->id) : $q->whereNull('user_id')->where('email', $email))
                ->where('last_seen_at', '>=', now()->subMinutes(30))
                ->first(['id']);
            if ($recent !== null) {
                DB::table('user_problem_events')->where('id', $recent->id)->update(['occurrences' => DB::raw('occurrences + 1'), 'last_seen_at' => now(), 'errors' => $errors !== [] ? json_encode($errors) : null]);

                return;
            }
            DB::table('user_problem_events')->insert([
                'user_id' => $user?->id,
                'email' => $email,
                'role' => $learner[0] ?? null,
                'action' => $action,
                'method' => $request->method(),
                'path' => mb_substr($path, 0, 255),
                'status' => $status,
                'message' => $message,
                'errors' => $errors !== [] ? json_encode($errors) : null,
                'ip' => $request->ip(),
                'last_seen_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('Could not record a student problem', ['error' => $e->getMessage()]);
        }
    }

    /** @return array{0: ?string, 1: array<string, string>} */
    private function readBody(Response $response): array
    {
        $body = json_decode((string) $response->getContent(), true);
        if (! is_array($body)) {
            return [$response->getStatusCode() >= 500 ? 'Server error' : null, []];
        }
        $message = is_string($body['message'] ?? null) ? mb_substr($body['message'], 0, 500) : null;
        $errors = [];
        foreach (array_slice((array) ($body['errors'] ?? []), 0, 20, true) as $field => $msgs) {
            $errors[(string) $field] = mb_substr(is_array($msgs) ? (string) ($msgs[0] ?? '') : (string) $msgs, 0, 300);
        }
        if ($response->getStatusCode() >= 500 && ! config('app.debug')) {
            $message = $message ?: 'Server error';
        }

        return [$message, $errors];
    }

    private function action(string $method, string $path): string
    {
        foreach (self::ACTIONS as [$m, $pattern, $label]) {
            if (($m === '*' || $m === $method) && preg_match($pattern, $path, $match)) {
                return isset($match[1]) && str_contains($label, '$1') ? str_replace('$1', str_replace('_', ' ', strtolower($match[1])), $label) : $label;
            }
        }

        return mb_substr("$method /" . preg_replace('#^api/v1/#', '', $path), 0, 120);
    }

    public function summary(): array
    {
        $counts = DB::table('user_problem_events')->selectRaw('state, COUNT(*) as n')->groupBy('state')->pluck('n', 'state');

        return [
            'open' => (int) ($counts['OPEN'] ?? 0),
            'escalated' => (int) ($counts['ESCALATED'] ?? 0),
            'resolved' => (int) ($counts['RESOLVED'] ?? 0),
            'last24h' => DB::table('user_problem_events')->where('last_seen_at', '>=', now()->subDay())->count(),
            'peopleAffected24h' => DB::table('user_problem_events')->where('last_seen_at', '>=', now()->subDay())->distinct()->count(DB::raw('COALESCE(user_id, email)')),
        ];
    }

    public function list(string $state, int $page, ?string $search, ?string $action = null): array
    {
        $q = DB::table('user_problem_events as e')
            ->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->leftJoin('users as eb', 'eb.id', '=', 'e.escalated_by')
            ->leftJoin('users as rb', 'rb.id', '=', 'e.resolved_by')
            ->select('e.*', 'u.first_name', 'u.last_name', 'u.username',
                DB::raw("TRIM(CONCAT(COALESCE(eb.first_name,''),' ',COALESCE(eb.last_name,''))) as escalated_by_name"),
                DB::raw("TRIM(CONCAT(COALESCE(rb.first_name,''),' ',COALESCE(rb.last_name,''))) as resolved_by_name"));
        if ($state !== 'ALL') {
            $q->where('e.state', $state);
        }
        if ($action) {
            $q->where('e.action', $action);
        }
        if ($search) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';
            $q->where(fn ($w) => $w->where('e.email', 'like', $like)->orWhere('u.first_name', 'like', $like)->orWhere('u.last_name', 'like', $like)
                ->orWhere('u.username', 'like', $like)->orWhere('e.message', 'like', $like)->orWhere('e.action', 'like', $like));
        }
        $p = $q->orderByDesc('e.last_seen_at')->paginate(25, ['*'], 'page', max(1, $page));

        return [
            'data' => collect($p->items())->map(fn ($e) => $this->row($e))->all(),
            'meta' => ['page' => $p->currentPage(), 'lastPage' => $p->lastPage(), 'total' => $p->total()],
            'actions' => DB::table('user_problem_events')->distinct()->orderBy('action')->pluck('action')->all(),
        ];
    }

    private function row(object $e): array
    {
        $name = trim(($e->first_name ?? '') . ' ' . ($e->last_name ?? ''));

        return [
            'id' => (int) $e->id,
            'person' => ['userId' => $e->user_id !== null ? (int) $e->user_id : null, 'name' => $name !== '' ? $name : null, 'email' => $e->email, 'username' => $e->username ?? null, 'role' => $e->role],
            'action' => $e->action,
            'method' => $e->method,
            'path' => $e->path,
            'status' => (int) $e->status,
            'message' => $e->message,
            'errors' => $e->errors ? json_decode($e->errors, true) : [],
            'occurrences' => (int) $e->occurrences,
            'firstSeenAt' => \Illuminate\Support\Carbon::parse($e->created_at)->toIso8601String(),
            'lastSeenAt' => \Illuminate\Support\Carbon::parse($e->last_seen_at)->toIso8601String(),
            'state' => $e->state,
            'escalation' => $e->escalated_at ? ['note' => $e->escalation_note, 'by' => $e->escalated_by_name ?: null, 'at' => \Illuminate\Support\Carbon::parse($e->escalated_at)->toIso8601String()] : null,
            'resolution' => $e->resolved_at ? ['note' => $e->resolution_note, 'by' => $e->resolved_by_name ?: null, 'at' => \Illuminate\Support\Carbon::parse($e->resolved_at)->toIso8601String()] : null,
        ];
    }

    private function find(int $id): object
    {
        $e = DB::table('user_problem_events')->where('id', $id)->first();
        if ($e === null) {
            throw new HttpException(404, 'Problem not found.');
        }

        return $e;
    }

    /** An admin hands a problem to the super admins (each gets an in-app notification). */
    public function escalate(int $id, string $note, User $actor): void
    {
        $e = $this->find($id);
        if ($e->state === 'RESOLVED') {
            throw new HttpException(422, 'This problem is already resolved.');
        }
        DB::table('user_problem_events')->where('id', $id)->update(['state' => 'ESCALATED', 'escalation_note' => $note, 'escalated_by' => $actor->id, 'escalated_at' => now(), 'updated_at' => now()]);

        $who = $e->email ?? 'a student';
        $superAdmins = User::query()->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))->whereNull('deleted_at')->get();
        foreach ($superAdmins as $sa) {
            try {
                $this->notifications->send([
                    'userId' => $sa->id,
                    'channel' => 'IN_APP',
                    'subject' => mb_substr("Escalated: {$e->action} failed for $who", 0, 200),
                    'body' => trim("{$actor->first_name} {$actor->last_name}") . " escalated a student problem: {$e->action} failed for $who (" . ($e->message ?: "HTTP {$e->status}") . ").\nNote: $note\nOpen Auditing > Student Problems > Escalated.",
                ], $actor);
            } catch (Throwable $ex) {
                Log::warning('Escalation notification failed', ['superAdmin' => $sa->id, 'error' => $ex->getMessage()]);
            }
        }
    }

    /** Escalated problems are closed by a super admin; open ones by any admin. */
    public function resolve(int $id, ?string $note, User $actor): void
    {
        $e = $this->find($id);
        if ($e->state === 'ESCALATED' && ! $actor->isSuperAdmin()) {
            throw new HttpException(403, 'Only a super admin can close an escalated problem.');
        }
        DB::table('user_problem_events')->where('id', $id)->update(['state' => 'RESOLVED', 'resolution_note' => $note, 'resolved_by' => $actor->id, 'resolved_at' => now(), 'updated_at' => now()]);
    }

    public function reopen(int $id): void
    {
        $this->find($id);
        DB::table('user_problem_events')->where('id', $id)->update(['state' => 'OPEN', 'resolved_at' => null, 'resolved_by' => null, 'resolution_note' => null, 'updated_at' => now()]);
    }
}
