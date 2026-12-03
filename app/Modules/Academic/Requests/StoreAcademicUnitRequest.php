<?php

namespace App\Modules\Academic\Requests;

use App\Models\Academic\AcademicUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * api-v2.md §"Academic Structure" POST /academic-structure/units. Either a
 * pure structural node (no linkedEntity), or a mirror node — validated to
 * ensure the target entity exists and isn't already mirrored elsewhere
 * (one entity <-> one mirror AcademicUnit).
 */
class StoreAcademicUnitRequest extends FormRequest
{
    // A18 (2026-09-15) — 'major_program' added so a MajorProgram can get
    // its own root node in the tree, per major-program-scoping/README.md
    // §4.E's original design.
    private const LINKABLE_TYPES = ['faculty', 'department', 'program', 'level', 'semester', 'major_program'];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'typeCode' => ['required', 'string', 'exists:academic_unit_types,code'],
            'parentId' => ['nullable', 'integer', 'exists:academic_units,id'],
            'name' => ['required', 'string', 'max:200'],
            'sortOrder' => ['sometimes', 'integer'],
            'linkedEntity' => ['sometimes', 'nullable', 'array'],
            'linkedEntity.type' => ['required_with:linkedEntity', 'in:' . implode(',', self::LINKABLE_TYPES)],
            'linkedEntity.id' => ['required_with:linkedEntity', 'integer'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v) {
            $linked = $this->input('linkedEntity');
            if (!is_array($linked) || !isset($linked['type'], $linked['id'])) {
                return;
            }

            $column = "{$linked['type']}_id";
            $exists = AcademicUnit::query()->where($column, $linked['id'])->exists();
            if ($exists) {
                $v->errors()->add('linkedEntity.id', 'That entity is already mirrored by another AcademicUnit.');
            }
        });
    }
}
