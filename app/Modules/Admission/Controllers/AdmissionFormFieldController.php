<?php

namespace App\Modules\Admission\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Admission\AdmissionFormField;
use App\Models\Admission\AdmissionStepDefinition;
use App\Models\User;
use App\Modules\Admission\Requests\CreateAdmissionFormFieldRequest;
use App\Modules\Admission\Requests\UpdateAdmissionFormFieldRequest;
use App\Modules\Admission\Services\AdmissionFormFieldService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Multi-Program Platform §B — /admissions/config/steps/{step}/fields. Same
 * read-any-authenticated-user / write-admin-only split as its parent,
 * AdmissionStepController.
 */
class AdmissionFormFieldController extends Controller
{
    public function __construct(private readonly AdmissionFormFieldService $fields)
    {
    }

    public function index(Request $request, AdmissionStepDefinition $step): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->fields->list($step)->map(fn(AdmissionFormField $f) => $this->serialize($f))->values()->all()]);
    }

    public function store(CreateAdmissionFormFieldRequest $request, AdmissionStepDefinition $step): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $field = $this->fields->create($step, $request->validated(), $admin);

        return response()->json(['data' => $this->serialize($field)], Response::HTTP_CREATED);
    }

    public function update(UpdateAdmissionFormFieldRequest $request, AdmissionStepDefinition $step, AdmissionFormField $field): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        abort_unless($field->admission_step_definition_id === $step->id, Response::HTTP_NOT_FOUND, 'Field not found on this step.');

        $updated = $this->fields->update($field, $request->validated(), $admin);

        return response()->json(['data' => $this->serialize($updated)]);
    }

    public function destroy(Request $request, AdmissionStepDefinition $step, AdmissionFormField $field): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        abort_unless($field->admission_step_definition_id === $step->id, Response::HTTP_NOT_FOUND, 'Field not found on this step.');

        $this->fields->delete($field, $admin);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(AdmissionFormField $f): array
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
            'isActive' => $f->is_active,
            'systemKey' => $f->system_key,
            'lockedRequired' => $f->locked_required,
            'visibleWhen' => $f->visible_when,
            'parentFieldId' => $f->parent_field_id,
            'children' => $f->relationLoaded('children')
                ? $f->children->map(fn(AdmissionFormField $c) => $this->serialize($c))->values()->all()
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
