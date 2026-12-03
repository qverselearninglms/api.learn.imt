<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shared guards for the Results-from-Moodle controllers: permission-based (not role-name) checks, contract meta. */
abstract class ResultBaseController extends Controller
{
    protected function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** 403 unless the caller holds the named permission (super_admin bypasses inside User::hasPermission). */
    protected function need(Request $request, string $permission): User
    {
        $user = $this->actor($request);
        abort_unless($user->hasPermission($permission), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /**
     * B13.1 — a write/action permission that ALSO refuses a caller whose only relevant role is TUTOR, in code,
     * whatever permissions a reseed or a manual grant may have attached to that role. Tutors grade only in Moodle
     * (contract C2.1); UI absence and permission rows are not the control, this is.
     */
    protected function needWrite(Request $request, string $permission): User
    {
        $user = $this->need($request, $permission);
        abort_if(app(\App\Modules\Result\Services\ResultScope::class)->isTutorOnly($user), Response::HTTP_FORBIDDEN, 'Tutors cannot perform this action; grades are entered in Moodle.');

        return $user;
    }

    protected function perPage(Request $request): int
    {
        return min(max((int) $request->integer('limit', 20), 1), 100);
    }

    /**
     * B25/brief item 9 — a SESSION-structured major program's session has
     * no semester the caller can name; this resolves (or creates once) the
     * one auto-managed semester that covers it, so every existing
     * semester-keyed endpoint keeps working unchanged for these callers.
     */
    protected function resolveSessionSemesterId(int $academicSessionId): int
    {
        $session = \App\Models\Academic\AcademicSession::query()->findOrFail($academicSessionId);

        return app(\App\Modules\Academic\Services\SessionSemesterResolver::class)->forSession($session)->id;
    }

    /** @return array{total: int, page: int, limit: int, totalPages: int} */
    protected function meta(LengthAwarePaginator $p): array
    {
        return ['total' => $p->total(), 'page' => $p->currentPage(), 'limit' => $p->perPage(), 'totalPages' => $p->lastPage()];
    }
}
