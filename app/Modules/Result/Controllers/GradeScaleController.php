<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Result\GradeScale;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Result\Requests\CreateGradeScaleRequest;
use App\Modules\Result\Requests\UpdateGradeScaleRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class GradeScaleController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);
        // Legacy list = the default 5-point scheme's bands only (grading_scheme_id NULL); other schemes' bands live under /results/grading-schemes/{id}/grade-scales.
        $scales = GradeScale::query()->whereNull('grading_scheme_id')->orderByDesc('min_score')->get();

        return response()->json(['data' => $scales->map(fn(GradeScale $s) => $this->serialize($s))->values()->all()]);
    }

    public function store(CreateGradeScaleRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $scale = GradeScale::query()->create([
            'grade' => strtoupper($payload['grade']),
            'min_score' => $payload['minScore'],
            'max_score' => $payload['maxScore'],
            'grade_point' => $payload['gradePoint'],
            'description' => $payload['description'] ?? null,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'GradeScale', 'entityId' => $scale->id, 'newValues' => $scale->only(['grade', 'min_score', 'max_score', 'grade_point', 'description'])]);

        return response()->json(['data' => $this->serialize($scale)], Response::HTTP_CREATED);
    }

    public function update(UpdateGradeScaleRequest $request, GradeScale $gradeScale): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $gradeScale->only(['grade', 'min_score', 'max_score', 'grade_point', 'description']);

        $gradeScale->update(array_filter([
            'grade' => isset($payload['grade']) ? strtoupper($payload['grade']) : null,
            'min_score' => $payload['minScore'] ?? null,
            'max_score' => $payload['maxScore'] ?? null,
            'grade_point' => $payload['gradePoint'] ?? null,
            'description' => array_key_exists('description', $payload) ? $payload['description'] : null,
        ], static fn ($v) => $v !== null));

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'GradeScale', 'entityId' => $gradeScale->id, 'oldValues' => $old, 'newValues' => $gradeScale->only(['grade', 'min_score', 'max_score', 'grade_point', 'description'])]);

        return response()->json(['data' => $this->serialize($gradeScale->fresh())]);
    }

    public function destroy(Request $request, GradeScale $gradeScale): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $gradeScale->only(['grade', 'min_score', 'max_score', 'grade_point', 'description']);
        $gradeScale->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'GradeScale', 'entityId' => $gradeScale->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(GradeScale $s): array
    {
        return [
            'id' => $s->id,
            'grade' => $s->grade,
            'minScore' => (float) $s->min_score,
            'maxScore' => (float) $s->max_score,
            'gradePoint' => $s->grade_point !== null ? (float) $s->grade_point : null,
            'description' => $s->description,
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
