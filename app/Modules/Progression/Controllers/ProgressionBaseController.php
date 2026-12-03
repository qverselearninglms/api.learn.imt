<?php

namespace App\Modules\Progression\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Shared guards for the session-promotion controllers (A47) — permission-based, matching ResultBaseController's pattern. */
abstract class ProgressionBaseController extends Controller
{
    protected function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    protected function need(Request $request, string $permission): User
    {
        $user = $this->actor($request);
        abort_unless($user->hasPermission($permission), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    protected function needStudentSelf(Request $request): User
    {
        $user = $this->actor($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless($user->hasAnyRole('student') && $user->student !== null, Response::HTTP_FORBIDDEN, 'This endpoint is for students only.');

        return $user;
    }

    /** 403 unless the caller's major-program scope includes this id ('ALL' = unrestricted). */
    protected function assertMajorProgramInScope(User $user, ?int $majorProgramId): void
    {
        $scope = $user->majorProgramScope();
        if ($scope === 'ALL' || $majorProgramId === null) {
            return;
        }
        $ids = collect($scope)->pluck('id')->all();
        abort_unless(in_array($majorProgramId, $ids, true), Response::HTTP_FORBIDDEN, 'OUT_OF_SCOPE: this record is not within your assigned scope.');
    }
}
