<?php

namespace App\Modules\Course\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\User;
use App\Modules\Course\Requests\GenerateCurriculumOfferingsRequest;
use App\Modules\Course\Services\CurriculumOfferingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Curriculum offerings (2026-11-25), admin and super admin: make a session's
 * course offerings from the curriculum (each course's level and curriculum
 * semester). This also runs on its own; the button is for "do it now".
 */
class CurriculumOfferingController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly CurriculumOfferingService $curriculum) {}

    /** POST /courses/offerings/generate { sessionId? } */
    public function generate(GenerateCurriculumOfferingsRequest $request): JsonResponse
    {
        $user = $this->requireAdmin($request);
        $sessionId = $request->validated()['sessionId'] ?? null;

        if ($sessionId !== null) {
            $session = AcademicSession::query()->findOrFail((int) $sessionId);
            $this->assertMajorProgramInScope($user, $session->major_program_id !== null ? (int) $session->major_program_id : null);
            $result = $this->curriculum->generateForSession($session, $user);
            unset($result['semesters']);

            return response()->json(['data' => $result + ['sessions' => 1]]);
        }

        $scope = $user->majorProgramScope();

        return response()->json(['data' => $this->curriculum->generateUpcoming($user, $scope === 'ALL' ? null : collect($scope)->pluck('id')->all())]);
    }

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
