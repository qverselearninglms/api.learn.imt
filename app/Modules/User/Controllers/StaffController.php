<?php

namespace App\Modules\User\Controllers;

use App\Models\User\Staff;
use App\Modules\User\Requests\CreateStaffRequest;
use App\Modules\User\Requests\ListStaffRequest;
use App\Modules\User\Requests\ResendStaffInviteRequest;
use App\Modules\User\Requests\UpdateStaffRequest;
use App\Modules\User\Resources\StaffResource;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StaffController extends BaseUserController
{
    public function __construct(private readonly UserModuleService $service) {}

    public function index(ListStaffRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $this->paginatedResponse(
            $this->service->listStaff($request->validated()),
            StaffResource::class
        );
    }

    public function show(Request $request, Staff $staff): JsonResponse
    {
        $actor = $this->actor($request);
        $staff = $this->service->getStaff($staff);

        $this->requireSelfOrRoles($actor, $staff->user_id, ['admin']);

        return $this->resourceResponse(new StaffResource($staff));
    }

    /**
     * Create-or-Attach, added 2026-09-23 — see LecturerController::store()'s
     * own comment for why this builds the response manually.
     */
    public function store(CreateStaffRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        $result = $this->service->createStaff($request->validated(), $actor, $request);

        return response()->json(array_merge(
            ['data' => (new StaffResource($result['staff']))->resolve()],
            array_diff_key($result, ['staff' => null])
        ), Response::HTTP_CREATED);
    }

    public function update(UpdateStaffRequest $request, Staff $staff): JsonResponse
    {
        $actor = $this->actor($request);
        $staff = $this->service->getStaff($staff);

        $this->requireSelfOrRoles($actor, $staff->user_id, ['admin']);

        return $this->resourceResponse(new StaffResource(
            $this->service->updateStaff($staff, $request->validated(), $actor, $request)
        ));
    }

    /**
     * Create-or-Attach, added 2026-09-23 (sandbox/create-or-attach/
     * API_CONTRACTS.md §2, "worth doing") — mirrors LecturerController's
     * own resendInvite() exactly, one role narrower (admin only, no HOD
     * equivalent for Staff/Bursary/Dean/Director accounts).
     */
    public function resendInvite(ResendStaffInviteRequest $request, Staff $staff): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        $result = $this->service->resendStaffInvite($staff, $request->validated(), $actor, $request);

        return response()->json(['data' => $result], Response::HTTP_CREATED);
    }
}
