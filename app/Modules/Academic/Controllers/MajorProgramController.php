<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
use App\Models\User;
use App\Modules\Academic\Requests\CreateMajorProgramRequest;
use App\Modules\Academic\Requests\UpdateMajorProgramRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Major-Program Scoping, README.md §4.A / API_CONTRACTS.md §6.
 */
class MajorProgramController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $majorPrograms = MajorProgram::query()
            ->withCount('programs')
            ->orderBy('name')
            ->get();

        $activeSessionByMajorProgramId = AcademicSession::query()
            ->where('is_active', true)
            ->whereIn('major_program_id', $majorPrograms->pluck('id'))
            ->pluck('id', 'major_program_id');

        $sharedActiveSessionId = AcademicSession::query()->where('is_active', true)->whereNull('major_program_id')->value('id');

        return response()->json(['data' => $majorPrograms->map(
            fn(MajorProgram $mp) => $this->serialize($mp, $activeSessionByMajorProgramId->get($mp->id) ?? $sharedActiveSessionId)
        )->values()->all()]);
    }

    public function show(Request $request, MajorProgram $majorProgram): JsonResponse
    {
        $this->authenticatedUser($request);
        $majorProgram->loadCount('programs');

        $activeSessionId = AcademicSession::activeFor($majorProgram->id)?->id;

        return response()->json(['data' => $this->serialize($majorProgram, $activeSessionId)]);
    }

    public function store(CreateMajorProgramRequest $request): JsonResponse
    {
        $admin = $this->requireManagePermission($request);
        $payload = $request->validated();

        $majorProgram = MajorProgram::query()->create([
            'code' => strtoupper($payload['code']),
            'name' => $payload['name'],
            'description' => $payload['description'] ?? null,
            'is_active' => true,
            'term_structure' => $payload['termStructure'] ?? 'SEMESTER',
        ]);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'MajorProgram', 'entityId' => $majorProgram->id, 'newValues' => $payload]);
        Log::info('Major program created', ['majorProgramId' => $majorProgram->id, 'adminId' => $admin->id]);

        return response()->json(['data' => $this->serialize($majorProgram, null)], Response::HTTP_CREATED);
    }

    public function update(UpdateMajorProgramRequest $request, MajorProgram $majorProgram): JsonResponse
    {
        $admin = $this->requireManagePermission($request);
        $payload = $request->validated();
        $old = $majorProgram->only(['code', 'name', 'description', 'is_active']);

        $updates = [];
        if (array_key_exists('code', $payload)) {
            $updates['code'] = strtoupper($payload['code']);
        }
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('description', $payload)) {
            $updates['description'] = $payload['description'];
        }
        if (array_key_exists('isActive', $payload)) {
            $updates['is_active'] = $payload['isActive'];
        }
        if (array_key_exists('termStructure', $payload)) {
            $updates['term_structure'] = $payload['termStructure'];
        }
        if (array_key_exists('moodleRootCategoryId', $payload)) {
            $updates['moodle_root_category_id'] = $payload['moodleRootCategoryId'];
        }
        if (array_key_exists('structureProfile', $payload)) {
            $updates['structure_profile'] = $payload['structureProfile'];
        }
        if (array_key_exists('structureProfilePreset', $payload)) {
            $updates['structure_profile'] = \App\Modules\MoodleSync\Support\StructureProfile::PRESETS[$payload['structureProfilePreset']];
        }

        $majorProgram->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'MajorProgram', 'entityId' => $majorProgram->id, 'oldValues' => $old, 'newValues' => $payload]);

        return response()->json(['data' => $this->serialize($majorProgram->fresh(), null)]);
    }

    /** API_CONTRACTS.md §6 — blocked (409) while any Program still references it, same immutable-once-referenced convention as the rest of Academic Structure. */
    public function destroy(Request $request, MajorProgram $majorProgram): JsonResponse
    {
        $admin = $this->requireManagePermission($request);

        abort_if(
            $majorProgram->programs()->exists(),
            Response::HTTP_CONFLICT,
            'MAJOR_PROGRAM_HAS_PROGRAMS: Cannot delete a major program that still has programs assigned to it. Reassign those programs first.'
        );

        $majorProgramId = $majorProgram->id;
        $majorProgram->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'MajorProgram', 'entityId' => $majorProgramId]);
        Log::info('Major program deleted', ['majorProgramId' => $majorProgramId, 'adminId' => $admin->id]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(MajorProgram $mp, ?int $activeSessionId): array
    {
        return [
            'id' => $mp->id,
            'code' => $mp->code,
            'name' => $mp->name,
            'description' => $mp->description,
            'isActive' => $mp->is_active,
            // B25/brief item 9 — lets the frontend ask for a semester only
            // when this major program actually has semesters at all.
            'termStructure' => $mp->term_structure,
            'moodleRootCategoryId' => $mp->moodle_root_category_id,
            'structureProfile' => $mp->structure_profile,
            'programCount' => $mp->programs_count ?? $mp->programs()->count(),
            'activeSessionId' => $activeSessionId,
            'createdAt' => optional($mp->created_at)?->toISOString(),
            'updatedAt' => optional($mp->updated_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    /** Admins retain access; delegated roles must hold the explicit catalog permission. */
    private function requireManagePermission(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless(
            $user->hasAnyRole('admin') || $user->hasPermission('major-programs.manage'),
            Response::HTTP_FORBIDDEN,
            'You are not allowed to manage major programs.'
        );

        return $user;
    }
}
