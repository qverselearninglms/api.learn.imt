<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\Cohort;
use App\Models\User;
use App\Modules\Academic\Requests\CreateCohortRequest;
use App\Modules\Academic\Requests\TransitionCohortRequest;
use App\Modules\Academic\Requests\UpdateCohortRequest;
use App\Modules\Academic\Services\CohortService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Program Structure Depth — sandbox/program-structure-depth/API_CONTRACTS.md §2. */
class CohortController extends Controller
{
    public function __construct(private readonly CohortService $cohorts)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $filters = $request->only(['programId', 'status']);
        $cohorts = $this->cohorts->list($filters);

        return response()->json([
            'data' => $cohorts->map(fn(Cohort $c) => $this->serialize($c))->values()->all(),
            'meta' => ['page' => 1, 'perPage' => $cohorts->count(), 'total' => $cohorts->count()],
        ]);
    }

    public function store(CreateCohortRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $cohort = $this->cohorts->create($request->validated(), $admin);

        return response()->json($this->serialize($cohort), Response::HTTP_CREATED);
    }

    public function update(UpdateCohortRequest $request, Cohort $cohort): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $cohort = $this->cohorts->update($cohort, $request->validated(), $admin);

        return response()->json($this->serialize($cohort));
    }

    public function transition(TransitionCohortRequest $request, Cohort $cohort): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $cohort = $this->cohorts->transition($cohort, $payload['status'], $payload['reason'] ?? null, $admin);

        return response()->json($this->serialize($cohort));
    }

    public function destroy(Request $request, Cohort $cohort): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->cohorts->delete($cohort, $admin);

        return response()->json(['message' => 'Cohort deleted.']);
    }

    private function serialize(Cohort $c): array
    {
        return [
            'id' => $c->id,
            'programId' => $c->program_id,
            'programName' => $c->program?->name,
            'code' => $c->code,
            'name' => $c->name,
            'startDate' => optional($c->start_date)?->toDateString(),
            'endDate' => optional($c->end_date)?->toDateString(),
            'examWindowStart' => optional($c->exam_window_start)?->toDateString(),
            'examWindowEnd' => optional($c->exam_window_end)?->toDateString(),
            'capacity' => $c->capacity,
            'status' => $c->status,
            'enrolledCount' => (int) ($c->enrolled_count ?? 0),
            'createdAt' => optional($c->created_at)?->toISOString(),
            'updatedAt' => optional($c->updated_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
