<?php

namespace App\Modules\Academic\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\User;
use App\Modules\Academic\Requests\StoreAcademicUnitRequest;
use App\Modules\Academic\Requests\UpdateAcademicUnitRequest;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Multi-Structure Portal restructure, api-v2.md §"Academic Structure" —
 * /academic-structure/units. The generic tree an admin builds through
 * the Structure Builder — either mirroring real Faculty/Department/
 * Program/Level/Semester rows, or standing alone as pure structural
 * nodes (e.g. a secondary school's Section/Stream) with no backing
 * table. Admin only throughout.
 */
class AcademicUnitController extends Controller
{
    public function __construct(private readonly AuditService $audit)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->requireAdmin($request);

        $query = AcademicUnit::query()->with('type')->withCount('children')->orderBy('sort_order')->orderBy('name');

        if ($request->filled('parentId')) {
            $query->where('parent_id', (int) $request->query('parentId'));
        } elseif ($request->boolean('rootsOnly')) {
            $query->whereNull('parent_id');
        }

        if ($request->filled('typeId')) {
            $query->where('type_id', (int) $request->query('typeId'));
        }

        return response()->json(['data' => $query->get()->map(fn (AcademicUnit $u) => $this->serialize($u))->values()->all()]);
    }

    public function show(Request $request, AcademicUnit $unit): JsonResponse
    {
        $this->requireAdmin($request);
        $unit->load(['type', 'children.type']);

        return response()->json(['data' => [
            ...$this->serialize($unit),
            'children' => $unit->children->map(fn (AcademicUnit $c) => $this->serialize($c))->values()->all(),
        ]]);
    }

    public function store(StoreAcademicUnitRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $typeId = AcademicUnitType::query()->where('code', $payload['typeCode'])->firstOrFail()->id;

        $attributes = [
            'type_id' => $typeId,
            'parent_id' => $payload['parentId'] ?? null,
            'name' => $payload['name'],
            'sort_order' => $payload['sortOrder'] ?? 0,
        ];

        if (!empty($payload['linkedEntity'])) {
            $attributes["{$payload['linkedEntity']['type']}_id"] = $payload['linkedEntity']['id'];
        }

        $unit = AcademicUnit::query()->create($attributes);

        $this->audit->log(['userId' => $admin->id, 'action' => 'CREATE', 'entityType' => 'AcademicUnit', 'entityId' => $unit->id, 'newValues' => $attributes]);

        return response()->json(['data' => $this->serialize($unit->load('type'))], Response::HTTP_CREATED);
    }

    public function update(UpdateAcademicUnitRequest $request, AcademicUnit $unit): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $unit->only(['name', 'sort_order', 'parent_id']);

        $updates = [];
        if (array_key_exists('name', $payload)) {
            $updates['name'] = $payload['name'];
        }
        if (array_key_exists('sortOrder', $payload)) {
            $updates['sort_order'] = $payload['sortOrder'];
        }
        if (array_key_exists('parentId', $payload)) {
            $updates['parent_id'] = $payload['parentId'];
        }

        $unit->update($updates);

        $this->audit->log(['userId' => $admin->id, 'action' => 'UPDATE', 'entityType' => 'AcademicUnit', 'entityId' => $unit->id, 'oldValues' => $old, 'newValues' => $updates]);

        return response()->json(['data' => $this->serialize($unit->fresh('type'))]);
    }

    /** Cascades to children at the DB level (see the academic_units migration) — never deletes the linked entity row or anything on Moodle. */
    public function destroy(Request $request, AcademicUnit $unit): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $old = $this->serialize($unit);
        $unit->delete();

        $this->audit->log(['userId' => $admin->id, 'action' => 'DELETE', 'entityType' => 'AcademicUnit', 'entityId' => $unit->id, 'oldValues' => $old]);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(AcademicUnit $u): array
    {
        return [
            'id' => $u->id,
            'typeId' => $u->type_id,
            'typeCode' => $u->type?->code,
            'parentId' => $u->parent_id,
            'name' => $u->name,
            'sortOrder' => $u->sort_order,
            'linkedEntity' => $this->linkedEntitySummary($u),
            'isActive' => $u->is_active,
            'childCount' => $u->children_count ?? null,
        ];
    }

    private function linkedEntitySummary(AcademicUnit $u): ?array
    {
        return match (true) {
            $u->faculty_id !== null => ['type' => 'faculty', 'id' => $u->faculty_id],
            $u->department_id !== null => ['type' => 'department', 'id' => $u->department_id],
            $u->program_id !== null => ['type' => 'program', 'id' => $u->program_id],
            $u->level_id !== null => ['type' => 'level', 'id' => $u->level_id],
            $u->semester_id !== null => ['type' => 'semester', 'id' => $u->semester_id],
            $u->major_program_id !== null => ['type' => 'major_program', 'id' => $u->major_program_id],
            default => null,
        };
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
