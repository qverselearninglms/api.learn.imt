<?php

namespace App\Modules\InstanceReset\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\InstanceReset\Exceptions\InstanceResetException;
use App\Modules\InstanceReset\InstanceResetService;
use App\Modules\InstanceReset\Requests\CreateResetRunRequest;
use App\Modules\InstanceReset\Requests\LockInstanceRequest;
use App\Modules\InstanceReset\Requests\PreviewResetRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Instance reset (proposal, 2026-10-05) API_CONTRACTS.md §1 — super_admin only, every route, reads included. */
class InstanceResetController extends Controller
{
    public function __construct(private readonly InstanceResetService $service)
    {
    }

    public function status(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->status()]);
    }

    public function groups(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->groups()]);
    }

    public function preview(PreviewResetRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $data = $this->service->preview($actor, $request->groupsInput());

        return response()->json(['data' => $data]);
    }

    public function createRun(CreateResetRunRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $validated = $request->validated();
        $data = $this->service->createRun($actor, $validated['previewId'], $validated['confirmation'], $validated['password']);

        return response()->json(['data' => $data], Response::HTTP_ACCEPTED)
            ->header('Location', '/api/v1/system/instance-reset/runs/' . $data['id']);
    }

    public function listRuns(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->listRuns()]);
    }

    public function showRun(Request $request, int $id): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->showRun($id)]);
    }

    public function lock(LockInstanceRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $validated = $request->validated();
        $data = $this->service->lock($actor, $validated['confirmation'], $validated['password']);

        return response()->json(['data' => $data]);
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');

        if (! $user->hasAnyRole('super_admin')) {
            throw InstanceResetException::make('FORBIDDEN', 'Only a super admin may use instance reset.', [], Response::HTTP_FORBIDDEN);
        }

        return $user;
    }
}
