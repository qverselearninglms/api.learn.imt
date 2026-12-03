<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admission\AdmissionFormField;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\User;
use App\Modules\Admission\Requests\CreateAdmissionStepRequest;
use App\Modules\Admission\Requests\ReorderAdmissionStepsRequest;
use App\Modules\Admission\Requests\UpdateAdmissionStepRequest;
use App\Modules\Admission\Services\AdmissionStepService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * MISSING_BACKEND_APIS.md §2.2 — /admissions/config/steps. Read is any
 * authenticated user (the two student-facing pages this backs need to
 * render the form before the applicant holds any admin/staff role);
 * every write is admin-only.
 */
class AdmissionStepController extends Controller
{
    public function __construct(private readonly AdmissionStepService $steps)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = AdmissionStepDefinition::query()->orderBy('step_order');
        if ($request->filled('group')) {
            $query->where('group', strtoupper((string) $request->query('group')));
        }
        // BACKEND_WORK_STILL_NEEDED (2026-09-14) A9 — the admin step-scoping
        // UI needs to browse/manage a specific program's (or category's)
        // scoped steps directly, not just resolve the effective merged list
        // (that's what /steps/effective is for).
        if ($request->filled('programId')) {
            $query->where('program_id', (int) $request->query('programId'));
        }
        if ($request->filled('programCategory')) {
            $query->where('program_category', strtoupper((string) $request->query('programCategory')));
        }
        // A22 — same browsing-filter convention as programId/programCategory above.
        if ($request->filled('majorProgramId')) {
            $query->where('major_program_id', (int) $request->query('majorProgramId'));
        }

        return response()->json(['data' => $query->get()->map(fn(AdmissionStepDefinition $s) => $this->serialize($s))->values()->all()]);
    }

    public function store(CreateAdmissionStepRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $step = $this->steps->create($request->validated(), $admin);

        return response()->json(['data' => $this->serialize($step)], Response::HTTP_CREATED);
    }

    public function update(UpdateAdmissionStepRequest $request, AdmissionStepDefinition $step): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $updated = $this->steps->update($step, $request->validated(), $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function destroy(Request $request, AdmissionStepDefinition $step): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $this->steps->delete($step, $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    /** PATCH /admissions/config/steps/reorder */
    public function reorder(ReorderAdmissionStepsRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $reordered = $this->steps->reorder($request->validated('group'), $request->validated('orderedIds'), $admin);

        return response()->json(['data' => $reordered->map(fn(AdmissionStepDefinition $s) => $this->serialize($s))->values()->all()]);
    }

    /**
     * GET /admissions/config/steps/effective?group=&programId=&majorProgramId=
     * — the runtime resolution endpoint applicant-facing UI calls, per
     * Multi-Program Platform §A. Does the resolution merge server-side
     * (AdmissionStepService::resolveEffective()) so every consumer gets
     * one already-correct answer. Response deliberately omits
     * isActive/programCategory/programId/majorProgramId — the caller
     * gets a final answer, not raw configuration.
     *
     * A23 (2026-09-15) — `?majorProgramId=` is a hard fork, not another
     * fallback tier: when present, resolution stays entirely within that
     * major program's own rows (program -> majorProgramId, no
     * programCategory/institution-default fallback at all — a key with
     * no row for this major program is simply absent). Omit it entirely
     * for the pre-A22 program -> category -> institution-default chain,
     * unchanged — what a deployment with zero or one major program keeps
     * using forever.
     */
    public function effective(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $group = strtoupper((string) $request->query('group', ''));
        abort_unless(in_array($group, ['PROCESS', 'FORM'], true), Response::HTTP_UNPROCESSABLE_ENTITY, 'group must be PROCESS or FORM.');

        $programId = $request->filled('programId') ? $request->integer('programId') : null;
        $majorProgramId = $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null;
        $resolved = $this->steps->resolveEffective($group, $programId, $majorProgramId);

        if ($group === 'FORM') {
            // API_CONTRACTS.md §3.3 — active fields only, ordered; children
            // eager-loaded one level for REPEATING_GROUP parents.
            $resolved->load(['fields' => fn($q) => $q->where('is_active', true)->orderBy('order'), 'fields.children' => fn($q) => $q->where('is_active', true)->orderBy('order')]);
        }

        return response()->json(['data' => $resolved->map(fn(AdmissionStepDefinition $s) => $this->serializeEffective($s, $group))->values()->all()]);
    }

    private function serialize(AdmissionStepDefinition $s): array
    {
        return [
            'id' => $s->id,
            'group' => $s->group,
            'key' => $s->step_key,
            'order' => $s->step_order,
            'label' => $s->label,
            'description' => $s->description,
            'icon' => $s->icon,
            'isRequired' => $s->is_required,
            'isActive' => $s->is_active,
            'programCategory' => $s->program_category,
            'programId' => $s->program_id,
            // A22 (2026-09-15) — third, orthogonal scope axis.
            'majorProgramId' => $s->major_program_id,
            // Dynamic Admission (added 2026-09-14) — PROCESS rows only; null for FORM.
            'type' => $s->stage_type,
            'config' => $s->config,
            'createdAt' => optional($s->created_at)?->toISOString(),
            'updatedAt' => optional($s->updated_at)?->toISOString(),
        ];
    }

    private function serializeEffective(AdmissionStepDefinition $s, string $group): array
    {
        $row = [
            'id' => $s->id,
            'group' => $s->group,
            'key' => $s->step_key,
            'order' => $s->step_order,
            'label' => $s->label,
            'description' => $s->description,
            'icon' => $s->icon,
            'isRequired' => $s->is_required,
        ];

        if ($group === 'PROCESS') {
            $row['type'] = $s->stage_type;
            $row['config'] = $s->config;
        }

        if ($group === 'FORM') {
            $row['fields'] = $s->fields
                ->filter(fn(AdmissionFormField $f) => $f->parent_field_id === null)
                ->map(fn(AdmissionFormField $f) => $this->serializeField($f))
                ->values()->all();
        }

        return $row;
    }

    private function serializeField(AdmissionFormField $f): array
    {
        return [
            'id' => $f->id,
            'key' => $f->key,
            'label' => $f->label,
            'type' => $f->type,
            'order' => $f->order,
            'isRequired' => $f->is_required,
            'helpText' => $f->help_text,
            'placeholder' => $f->placeholder,
            'width' => $f->width,
            'defaultValue' => $f->default_value,
            'options' => $f->options,
            'optionsSource' => $f->options_source,
            'dependsOn' => $f->depends_on,
            'validation' => $f->validation,
            'repeatable' => $f->repeatable,
            'systemKey' => $f->system_key,
            'lockedRequired' => $f->locked_required,
            'visibleWhen' => $f->visible_when,
            'parentFieldId' => $f->parent_field_id,
            'children' => $f->relationLoaded('children')
                ? $f->children->map(fn(AdmissionFormField $c) => $this->serializeField($c))->values()->all()
                : [],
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
