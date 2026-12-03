<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\Program;
use App\Models\User;
use App\Modules\Academic\Requests\CreateProgramRequest;
use App\Modules\Academic\Requests\UpdateProgramRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class ProgramController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = Program::query();
        if ($request->filled('departmentId')) {
            $query->where('department_id', $request->integer('departmentId'));
        }
        if ($request->filled('programCategory')) {
            $query->where('program_category', $request->query('programCategory'));
        }

        return response()->json(['data' => $query->orderBy('name')->get()->map(fn(Program $p) => $this->serialize($p))->values()->all()]);
    }

    public function show(Request $request, Program $program): JsonResponse
    {
        $this->authenticatedUser($request);
        $program->load('programCourses.course');

        return response()->json(['data' => [
            ...$this->serialize($program),
            'courses' => $program->programCourses->map(fn($pc) => [
                'id' => $pc->course->id,
                'code' => $pc->course->code,
                'title' => $pc->course->title,
                'creditUnits' => $pc->course->credit_units,
                'isRequired' => $pc->is_required,
            ])->values()->all(),
        ]]);
    }

    public function store(CreateProgramRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $program = Program::query()->create([
            'department_id' => $payload['departmentId'] ?? null,
            'parent_academic_unit_id' => $payload['parentAcademicUnitId'] ?? null,
            'major_program_id' => $payload['majorProgramId'] ?? null,
            'program_category' => $payload['programCategory'] ?? 'DEGREE',
            'grading_scheme_id' => $payload['gradingSchemeId'] ?? null,
            'entry_level_id' => $payload['entryLevelId'] ?? null,
            // Direct entry (2026-11-28): 200 level unless set; null when explicitly sent as null.
            'direct_entry_level_id' => array_key_exists('directEntryLevelId', $payload) ? $payload['directEntryLevelId'] : \Illuminate\Support\Facades\DB::table('levels')->where('numeric_value', 200)->value('id'),
            'name' => $payload['name'],
            'code' => strtoupper($payload['code']),
            'degree_type' => $payload['degreeType'],
            'duration_years' => $payload['durationYears'],
            'description' => $payload['description'] ?? null,
            'admission_requirements' => $payload['admissionRequirements'] ?? null,
            'min_credit_units' => $payload['minCreditUnits'],
            'is_active' => true,
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'Program', 'entityId' => $program->id, 'newValues' => $payload]);
        Log::info('Program created', ['programId' => $program->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($program)], Response::HTTP_CREATED);
    }

    public function update(UpdateProgramRequest $request, Program $program): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $program->only(['department_id', 'name', 'code', 'degree_type', 'duration_years', 'min_credit_units', 'is_active']);

        $updates = [];
        if (array_key_exists('departmentId', $payload)) {
            $updates['department_id'] = $payload['departmentId'];
        }
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('code', $payload)) {
            $updates['code'] = strtoupper($payload['code']);
        }
        if (array_key_exists('degreeType', $payload)) {
            $updates['degree_type'] = $payload['degreeType'];
        }
        if (array_key_exists('durationYears', $payload)) {
            $updates['duration_years'] = $payload['durationYears'];
        }
        if (array_key_exists('description', $payload)) {
            $updates['description'] = $payload['description'];
        }
        if (array_key_exists('admissionRequirements', $payload)) {
            $updates['admission_requirements'] = $payload['admissionRequirements'];
        }
        if (array_key_exists('minCreditUnits', $payload)) {
            $updates['min_credit_units'] = $payload['minCreditUnits'];
        }
        if (array_key_exists('programCategory', $payload)) {
            $updates['program_category'] = $payload['programCategory'];
        }
        if (array_key_exists('parentAcademicUnitId', $payload)) {
            $updates['parent_academic_unit_id'] = $payload['parentAcademicUnitId'];
        }
        if (array_key_exists('gradingSchemeId', $payload)) {
            $updates['grading_scheme_id'] = $payload['gradingSchemeId'];
        }
        if (array_key_exists('majorProgramId', $payload)) {
            $updates['major_program_id'] = $payload['majorProgramId'];
        }
        if (array_key_exists('entryLevelId', $payload)) {
            $updates['entry_level_id'] = $payload['entryLevelId'];
        }
        if (array_key_exists('directEntryLevelId', $payload)) {
            $updates['direct_entry_level_id'] = $payload['directEntryLevelId'];
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }

        $program->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'Program', 'entityId' => $program->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($program->fresh())]);
    }

    public function destroy(Request $request, Program $program): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = ['isActive' => $program->is_active];
        $program->update(['is_active' => false]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'Program', 'entityId' => $program->id, 'oldValues' => $old, 'newValues' => ['isActive' => false]]);
        Log::info('Program deactivated', ['programId' => $program->id, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(Program $p): array
    {
        return [
            'id' => $p->id,
            'departmentId' => $p->department_id,
            'name' => $p->name,
            'code' => $p->code,
            'degreeType' => $p->degree_type,
            'durationYears' => $p->duration_years,
            'description' => $p->description,
            'admissionRequirements' => $p->admission_requirements,
            'minCreditUnits' => $p->min_credit_units,
            'programCategory' => $p->program_category,
            'parentAcademicUnitId' => $p->parent_academic_unit_id,
            'gradingSchemeId' => $p->grading_scheme_id,
            'majorProgramId' => $p->major_program_id,
            'entryLevelId' => $p->entry_level_id,
            'directEntryLevelId' => $p->direct_entry_level_id,
            'isActive' => $p->is_active,
            'createdAt' => optional($p->created_at)?->toISOString(),
            'updatedAt' => optional($p->updated_at)?->toISOString(),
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
