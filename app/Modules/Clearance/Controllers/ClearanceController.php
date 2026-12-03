<?php

namespace App\Modules\Clearance\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Clearance\StudentClearance;
use App\Models\User;
use App\Modules\Clearance\Requests\ApproveClearanceRequest;
use App\Modules\Clearance\Requests\RejectClearanceRequest;
use App\Modules\Clearance\Requests\RequestClearanceRequest;
use App\Modules\Clearance\Services\ClearanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ClearanceController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly ClearanceService $clearance)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireStaff($request);

        $query = StudentClearance::query()->with('clearanceType');
        foreach (['studentId' => 'student_id', 'typeId' => 'clearance_type_id', 'status' => 'status'] as $input => $column) {
            if ($request->filled($input)) {
                $query->where($column, $request->query($input));
            }
        }

        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // A36/"Clearance" — previously send-only, no server-side
        // enforcement). Scoped through the clearance's owning student's
        // program, same relation path listStudents() already scopes
        // through.
        $this->applyMajorProgramScope($query, $user, 'student.program', $request);

        $paginator = $query->orderByDesc('id')->paginate(min(max((int) $request->integer('limit', 15), 1), 100));

        return response()->json([
            'data' => collect($paginator->items())->map(fn(StudentClearance $c) => $this->serialize($c))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function show(Request $request, StudentClearance $clearance): JsonResponse
    {
        $this->requireStaffOrSelf($request, $clearance->student_id);
        $clearance->load('clearanceType');

        return response()->json(['data' => $this->serialize($clearance)]);
    }

    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $this->requireAdminOrSelf($request, $studentId);

        $clearances = StudentClearance::query()->with('clearanceType')->where('student_id', $studentId)->get();

        return response()->json(['data' => $clearances->map(fn(StudentClearance $c) => $this->serialize($c))->values()->all()]);
    }

    public function status(Request $request, int $studentId): JsonResponse
    {
        $this->requireAdminOrSelf($request, $studentId);

        return response()->json($this->clearance->getSummary($studentId));
    }

    public function store(RequestClearanceRequest $request): JsonResponse
    {
        $user = $this->requireAdminOrStudent($request);
        $payload = $request->validated();
        $this->ensureSelfStudentOrAdmin($user, $payload['studentId']);

        $clearance = $this->clearance->requestClearance($payload['studentId'], $payload['clearanceTypeId'], $user);

        return response()->json([
            'id' => $clearance->id,
            'studentId' => $clearance->student_id,
            'clearanceTypeId' => $clearance->clearance_type_id,
            'status' => $clearance->status,
            'requestedAt' => optional($clearance->requested_at)?->toISOString(),
            'clearanceType' => ['name' => $clearance->clearanceType->name],
        ], Response::HTTP_CREATED);
    }

    public function requestAll(Request $request, int $studentId): JsonResponse
    {
        $user = $this->requireAdminOrStudent($request);
        $this->ensureSelfStudentOrAdmin($user, $studentId);

        $results = $this->clearance->requestAll($studentId, $user);

        return response()->json(['data' => collect($results)->map(fn(StudentClearance $c) => $this->serialize($c))->values()->all()], Response::HTTP_CREATED);
    }

    public function approve(ApproveClearanceRequest $request, StudentClearance $clearance): JsonResponse
    {
        $approver = $this->requireApprover($request);
        $updated = $this->clearance->approve($clearance, $request->validated('comments'), $approver);

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'approverId' => $updated->approver_id,
            'approvedAt' => optional($updated->approved_at)?->toISOString(),
            'comments' => $updated->comments,
        ]);
    }

    public function reject(RejectClearanceRequest $request, StudentClearance $clearance): JsonResponse
    {
        $approver = $this->requireApprover($request);
        $updated = $this->clearance->reject($clearance, $request->validated('comments'), $approver);

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'approverId' => $updated->approver_id,
            'approvedAt' => optional($updated->approved_at)?->toISOString(),
            'comments' => $updated->comments,
        ]);
    }

    private function serialize(StudentClearance $c): array
    {
        return [
            'id' => $c->id,
            'studentId' => $c->student_id,
            'clearanceTypeId' => $c->clearance_type_id,
            'clearanceType' => $c->relationLoaded('clearanceType') && $c->clearanceType !== null ? ['id' => $c->clearanceType->id, 'name' => $c->clearanceType->name] : null,
            'status' => $c->status,
            'approverId' => $c->approver_id,
            'approvedAt' => optional($c->approved_at)?->toISOString(),
            'comments' => $c->comments,
            'requestedAt' => optional($c->requested_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireAdminOrStudent(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'student']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    /**
     * No dedicated "approver" role exists yet (clearance approvers are
     * department/office staff — Library, Bursary, ICT, etc.) — staff or
     * admin is the practical, enforceable gate here.
     */
    private function requireApprover(Request $request): User
    {
        return $this->requireStaff($request);
    }

    private function requireStaffOrSelf(Request $request, int $studentId): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        return $user;
    }

    /**
     * "Admin, Self" — used for endpoints where the spec deliberately does NOT
     * grant Staff access (unlike GET /clearance/:id, which is "Admin, Staff, Self").
     */
    private function requireAdminOrSelf(Request $request, int $studentId): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this data.'
        );

        return $user;
    }

    private function ensureSelfStudentOrAdmin(User $user, int $studentId): void
    {
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You may only act on your own clearances.'
        );
    }
}
