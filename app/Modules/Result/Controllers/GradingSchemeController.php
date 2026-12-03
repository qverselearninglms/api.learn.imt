<?php

namespace App\Modules\Result\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Result\GradeScale;
use App\Models\Result\GradingScheme;
use App\Models\User;
use App\Modules\Result\Requests\CreateGradeScaleForSchemeRequest;
use App\Modules\Result\Requests\CreateGradingSchemeRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Multi-Structure Portal restructure, api-v2.md §"Grading Schemes" — Admin only. */
class GradingSchemeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $schemes = GradingScheme::query()->with('gradeScales')->orderBy('name')->get();

        return response()->json(['data' => $schemes->map(fn (GradingScheme $s) => $this->serialize($s))->values()->all()]);
    }

    public function store(CreateGradingSchemeRequest $request): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $scheme = GradingScheme::query()->create([
            'name' => $payload['name'],
            'scheme_type' => $payload['schemeType'],
            'pass_mark' => $payload['passMark'] ?? null,
            'ca_weight_percent' => $payload['caWeightPercent'] ?? null,
            'exam_weight_percent' => $payload['examWeightPercent'] ?? null,
            'is_active' => true,
        ]);

        return response()->json(['data' => $this->serialize($scheme->load('gradeScales'))], Response::HTTP_CREATED);
    }

    public function storeScale(CreateGradeScaleForSchemeRequest $request, GradingScheme $scheme): JsonResponse
    {
        $this->requireAdmin($request);
        $payload = $request->validated();

        $scale = GradeScale::query()->create([
            'grading_scheme_id' => $scheme->id,
            'grade' => strtoupper($payload['grade']),
            'min_score' => $payload['minScore'],
            'max_score' => $payload['maxScore'],
            'grade_point' => $payload['gradePoint'] ?? null,
            'description' => $payload['description'] ?? null,
        ]);

        return response()->json(['data' => $this->serializeScale($scale)], Response::HTTP_CREATED);
    }

    private function serialize(GradingScheme $s): array
    {
        return [
            'id' => $s->id,
            'name' => $s->name,
            'schemeType' => $s->scheme_type,
            'passMark' => $s->pass_mark !== null ? (float) $s->pass_mark : null,
            'caWeightPercent' => $s->ca_weight_percent,
            'examWeightPercent' => $s->exam_weight_percent,
            'isActive' => $s->is_active,
            'gradeScales' => $s->gradeScales->map(fn (GradeScale $sc) => $this->serializeScale($sc))->values()->all(),
        ];
    }

    private function serializeScale(GradeScale $s): array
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

    private function requireAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }
}
