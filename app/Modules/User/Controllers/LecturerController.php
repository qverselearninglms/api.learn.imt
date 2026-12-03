<?php

namespace App\Modules\User\Controllers;

use App\Models\User\Lecturer;
use App\Modules\MoodleSync\Services\MoodleSsoService;
use App\Modules\User\Requests\CreateLecturerRequest;
use App\Modules\User\Requests\ListLecturersRequest;
use App\Modules\User\Requests\ResendLecturerInviteRequest;
use App\Modules\User\Requests\UpdateLecturerRequest;
use App\Modules\User\Requests\UpdateOnboardingProgressRequest;
use App\Modules\User\Resources\LecturerResource;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class LecturerController extends BaseUserController
{
    public function __construct(
        private readonly UserModuleService $service,
        private readonly MoodleSsoService $sso,
    ) {}

    public function index(ListLecturersRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRolesOrPermission($actor, ['admin', 'staff'], 'tutors.view');

        return $this->paginatedResponse(
            $this->service->listLecturers($request->validated()),
            LecturerResource::class
        );
    }

    public function show(Request $request, Lecturer $lecturer): JsonResponse
    {
        $actor = $this->actor($request);
        $lecturer = $this->service->getLecturer($lecturer);

        $this->requireSelfOrRoles($actor, $lecturer->user_id, ['admin', 'staff']);

        return $this->resourceResponse(new LecturerResource($lecturer));
    }

    /**
     * MISSING_BACKEND_APIS.md §1.1b — same gap as StudentController::me(),
     * one role up: a tutor has no way to resolve their own Lecturer.id
     * from GET /auth/me alone.
     */
    public function me(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $lecturer = Lecturer::query()->where('user_id', $actor->id)->firstOrFail();

        return $this->resourceResponse(new LecturerResource($this->service->getLecturer($lecturer)));
    }

    /**
     * GET /users/lecturers/me/courses/{offeringId}/launch — mirrors
     * StudentCourseController::launch() exactly, added 2026-09-23
     * (sandbox/tutor-moodle-sync/API_CONTRACTS.md, "Tutor-facing Moodle
     * launch (SSO)"). See MoodleSsoService::buildLecturerCourseLaunchUrl()'s
     * own docblock for the three 409 gates.
     */
    public function myCourseLaunch(Request $request, int $offeringId): JsonResponse
    {
        $actor = $this->actor($request);
        $lecturer = Lecturer::query()->where('user_id', $actor->id)->firstOrFail();
        $redirectUrl = $this->sso->buildLecturerCourseLaunchUrl($lecturer, $offeringId);

        return response()->json(['redirectUrl' => $redirectUrl]);
    }

    /**
     * tutor_onboarding_workflow.md, tutor_onboarding_README.md.
     * Self only — a tutor marks their own first-login checklist steps.
     */
    public function updateMyOnboarding(UpdateOnboardingProgressRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $lecturer = Lecturer::query()->where('user_id', $actor->id)->firstOrFail();

        $progress = $this->service->updateOnboardingProgress($lecturer, $request->validated('step'));

        return response()->json(['data' => $progress]);
    }

    /**
     * Create-or-Attach, added 2026-09-23 — the service now returns
     * {lecturer, userCreated, ...inviteMeta} instead of a bare Lecturer,
     * so this builds the response manually instead of going through
     * resourceResponse() (which only ever wraps {data: ...}).
     */
    public function store(CreateLecturerRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        $result = $this->service->createLecturer($request->validated(), $actor, $request);

        return response()->json(array_merge(
            ['data' => (new LecturerResource($result['lecturer']))->resolve()],
            array_diff_key($result, ['lecturer' => null])
        ), Response::HTTP_CREATED);
    }

    public function update(UpdateLecturerRequest $request, Lecturer $lecturer): JsonResponse
    {
        $actor = $this->actor($request);
        $lecturer = $this->service->getLecturer($lecturer);

        $this->requireSelfOrRoles($actor, $lecturer->user_id, ['admin']);

        return $this->resourceResponse(new LecturerResource(
            $this->service->updateLecturer($lecturer, $request->validated(), $actor, $request)
        ));
    }

    /**
     * tutor_onboarding_workflow.md §6, tutor_onboarding_README.md §2 — NEW.
     * Admin/HOD fallback for a tutor who never received or lost their
     * onboarding email.
     */
    public function resendInvite(ResendLecturerInviteRequest $request, Lecturer $lecturer): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin', 'hod']);

        $result = $this->service->resendLecturerInvite($lecturer, $request->validated(), $actor, $request);

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }
}
