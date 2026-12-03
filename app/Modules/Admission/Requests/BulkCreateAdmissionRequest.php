<?php

namespace App\Modules\Admission\Requests;

use App\Models\Academic\Program;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * POST /admissions/bulk — no DTO shown in admission_README.md. Inferred shape:
 * an array of CreateAdmissionDto items, applied atomically per item.
 *
 * Program Structure Depth, API_CONTRACTS.md §1 — same category-conditional
 * levelId/sessionId/cohortId rule as CreateAdmissionRequest, reused via
 * its shared static validateProgramStructureFields() so the two never
 * drift apart.
 */
class BulkCreateAdmissionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'admissions' => ['required', 'array', 'min:1'],
            'admissions.*.applicationId' => ['required', 'integer', 'exists:admission_applications,id'],
            // Bug fixed 2026-09-17 — see CreateAdmissionRequest's own note
            // for the full story; admissionNumber is generated server-side
            // now (AdmissionOfferService::generateAdmissionNumber()),
            // sequentially per item within this same bulk request (each
            // item's Admission row commits before the next item's
            // generation query runs, since createOffer() isn't wrapped in
            // a transaction) — so 'distinct' is no longer meaningful here
            // either, the backend guarantees it regardless of what the
            // client sends.
            'admissions.*.admissionNumber' => ['sometimes', 'nullable', 'string', 'max:30'],
            'admissions.*.programId' => ['required', 'integer', 'exists:programs,id'],
            'admissions.*.levelId' => ['nullable', 'integer', 'exists:levels,id'],
            'admissions.*.sessionId' => ['nullable', 'integer', 'exists:academic_sessions,id'],
            'admissions.*.cohortId' => ['nullable', 'integer', 'exists:cohorts,id'],
            'admissions.*.admissionDate' => ['required', 'date'],
            'admissions.*.admissionType' => ['required', 'string', 'max:20'],
            'admissions.*.expiryDate' => ['nullable', 'date'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            foreach ((array) $this->input('admissions', []) as $item) {
                if (empty($item['programId'])) {
                    continue;
                }
                $program = Program::query()->find($item['programId']);
                if ($program === null) {
                    continue;
                }
                // Throws directly (HttpException) on the first bad item,
                // same as CreateAdmissionRequest — a 422 here means the
                // whole bulk payload is malformed, distinct from a
                // per-item failure during actual creation (which
                // AdmissionOfferService::bulkCreate() already reports
                // per-row in its {success:false, error} shape).
                CreateAdmissionRequest::validateProgramStructureFields(
                    $program,
                    $item['levelId'] ?? null,
                    $item['sessionId'] ?? null,
                    $item['cohortId'] ?? null,
                );
            }
        });
    }
}
