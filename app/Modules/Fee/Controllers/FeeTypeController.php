<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment\FeeGenerationJob;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Fee\Controllers\Concerns\AuthorizesFee;
use App\Modules\Fee\Requests\CreateFeeTypeRequest;
use App\Modules\Fee\Requests\UpdateFeeTypeRequest;
use App\Modules\Fee\Services\FeeGeneratorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class FeeTypeController extends Controller
{
    use AuthorizesFee;

    /** Categories that get bulk cohort-wide invoice generation on activation. fee_workflow.md §2. */
    private const COHORT_CATEGORIES = ['TUITION', 'CLEARANCE'];

    public function __construct(
        private readonly FeeGeneratorService $generator,
        private readonly AuditService $audit,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        $query = FeeType::query();

        foreach (['sessionId' => 'session_id', 'programId' => 'program_id', 'levelId' => 'level_id', 'category' => 'category'] as $input => $column) {
            if ($request->filled($input)) {
                $query->where($column, $request->input($input));
            }
        }

        // A12 — most-specific-plus-global: a major program's own fee types
        // plus the institution-wide (majorProgramId null) ones, same
        // resolution pattern as sessions.
        if ($request->filled('majorProgramId')) {
            $majorProgramId = $request->integer('majorProgramId');
            $query->where(function ($q) use ($majorProgramId) {
                $q->where('major_program_id', $majorProgramId)->orWhereNull('major_program_id');
            });
        }

        if ($request->has('active')) {
            $query->where('is_active', $request->boolean('active'));
        }

        if ($request->query('scope') === 'admission') {
            $query->whereIn('name', ['Application Fee', 'Acceptance Fee', 'Tuition Fee'])->where('is_active', true);

            return response()->json([
                'session' => app(\App\Modules\Academic\Services\ActiveTermResolver::class)->sessionForUser($request->user('api'))?->name,
                'fees' => $query->orderBy('name')->get()->map(fn(FeeType $f) => $this->serialize($f))->values()->all(),
            ]);
        }

        return response()->json(['data' => $query->orderBy('name')->get()->map(fn(FeeType $f) => $this->serialize($f))->values()->all()]);
    }

    public function show(Request $request, FeeType $feeType): JsonResponse
    {
        $this->authenticatedUser($request);

        return response()->json(['data' => $this->serialize($feeType)]);
    }

    /**
     * Live "how many students would this apply to" preview, callable both
     * against an already-saved fee type (feeTypeId) and while still
     * configuring one in the create form (raw sessionId/programId/levelId/
     * studentType) — same eligibility logic either way, since
     * FeeGeneratorService::eligibleStudentCount() only reads column values
     * off the FeeType instance it's given, never anything DB-generated, so
     * an unsaved instance built straight from the query params works
     * identically to activate()'s already-persisted one.
     */
    public function eligibleCount(Request $request): JsonResponse
    {
        $this->authenticatedUser($request);

        if ($request->filled('feeTypeId')) {
            $feeType = FeeType::query()->findOrFail($request->input('feeTypeId'));
        } else {
            $feeType = new FeeType([
                'session_id' => $request->input('sessionId'),
                'program_id' => $request->input('programId'),
                'level_id' => $request->input('levelId'),
                'major_program_id' => $request->input('majorProgramId'),
                'student_type' => $request->input('studentType', 'ALL'),
            ]);
        }

        return response()->json(['data' => ['eligibleCount' => $this->generator->eligibleStudentCount($feeType)]]);
    }

    public function store(CreateFeeTypeRequest $request): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $isInstitutionWideCategory = in_array($payload['category'], ['APPLICATION', 'ACCEPTANCE'], true);

        // E1, "Backend Work Still Needed" (2026-09-15) — APPLICATION/
        // ACCEPTANCE stay forced null-scoped for sessionId/levelId (an
        // applicant hasn't chosen a session/level yet when they pay these),
        // but majorProgramId/programId are no longer forced null — once
        // the Major Program Choice stage (A16) runs before these fees are
        // paid, a different application/acceptance fee per major program
        // is a normal requirement (e.g. a cheaper Certificate application
        // fee than Degree). majorProgramId is derived from programId when
        // only the latter is given (the request already validated that an
        // explicitly-sent majorProgramId agrees with programId's own).
        $programId = $payload['programId'] ?? null;
        $majorProgramId = $payload['majorProgramId'] ?? ($programId !== null ? \App\Models\Academic\Program::find($programId)?->major_program_id : null);

        $feeType = FeeType::query()->create([
            'name' => $payload['name'],
            'description' => $payload['description'] ?? null,
            'category' => $payload['category'],
            'amount' => $payload['amount'],
            'session_id' => $isInstitutionWideCategory ? null : ($payload['sessionId'] ?? null),
            'program_id' => $programId,
            'level_id' => $isInstitutionWideCategory ? null : ($payload['levelId'] ?? null),
            'major_program_id' => $majorProgramId,
            'student_type' => $payload['studentType'] ?? 'ALL',
            'is_mandatory' => $payload['isMandatory'] ?? true,
            'allow_installments' => $payload['allowInstallments'] ?? false,
            'default_due_date' => $payload['defaultDueDate'] ?? null,
            'is_recurring' => $payload['isRecurring'] ?? false,
            'credo_service_code' => ($payload['credoServiceCode'] ?? null) ?: null,
            'is_active' => false,
        ]);

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'CREATE',
            'entityType' => 'FeeType',
            'entityId' => $feeType->id,
            'newValues' => $feeType->only(['name', 'category', 'amount', 'session_id', 'program_id', 'level_id']),
        ]);

        return response()->json(['data' => $this->serialize($feeType)], Response::HTTP_CREATED);
    }

    public function update(UpdateFeeTypeRequest $request, FeeType $feeType): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();
        $old = $feeType->only(['name', 'description', 'category', 'amount', 'session_id', 'program_id', 'level_id', 'major_program_id', 'student_type', 'is_mandatory', 'allow_installments', 'default_due_date']);

        $map = [
            'name' => 'name', 'description' => 'description', 'category' => 'category', 'amount' => 'amount',
            'sessionId' => 'session_id', 'programId' => 'program_id', 'levelId' => 'level_id',
            'majorProgramId' => 'major_program_id',
            'studentType' => 'student_type', 'isMandatory' => 'is_mandatory', 'allowInstallments' => 'allow_installments',
            'defaultDueDate' => 'default_due_date', 'isRecurring' => 'is_recurring',
            'credoServiceCode' => 'credo_service_code',
        ];

        $updates = [];
        foreach ($map as $input => $column) {
            if (array_key_exists($input, $payload)) {
                $updates[$column] = $payload[$input];
            }
        }

        // A12 — same derive-from-programId as create, only when
        // majorProgramId itself wasn't explicitly sent.
        if (array_key_exists('programId', $updates) && !array_key_exists('majorProgramId', $updates)) {
            $updates['major_program_id'] = $updates['program_id'] !== null
                ? \App\Models\Academic\Program::find($updates['program_id'])?->major_program_id
                : null;
        }

        $feeType->update($updates);

        // A new amount reaches everyone who has not paid yet (2026-11-18:
        // the fee was set to ₦100 but applicants still saw ₦10,000 on the
        // invoice issued earlier). Only invoices with nothing paid are
        // re-priced; paid and part-paid ones keep the price they were paying.
        // An open checkout at the old amount is superseded the next time the
        // payer clicks Pay (PaymentService: different amount = new attempt).
        $repriced = 0;
        if (array_key_exists('amount', $updates) && abs((float) $old['amount'] - (float) $feeType->amount) >= 0.005) {
            $repriced = \App\Models\Payment\Invoice::query()->where('fee_type_id', $feeType->id)
                ->whereIn('status', ['PENDING', 'OVERDUE'])->where('amount_paid', '<=', 0)
                ->update(['amount' => $feeType->amount, 'updated_at' => now()]);
        }

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'UPDATE',
            'entityType' => 'FeeType',
            'entityId' => $feeType->id,
            'oldValues' => $old,
            'newValues' => $feeType->fresh()->only(array_values($map)) + ['unpaidInvoicesRepriced' => $repriced],
        ]);

        return response()->json(['data' => $this->serialize($feeType->fresh()) + ['unpaidInvoicesRepriced' => $repriced]]);
    }

    /**
     * fee_README.md — activation triggers bulk invoice generation for
     * mandatory/cohort fee categories. Runs synchronously (QUEUE_CONNECTION=sync,
     * no worker in this environment — same documented deviation as the
     * Notification module), so the returned `status` reflects the actual
     * outcome by response time rather than the literal spec string "QUEUED".
     */
    public function activate(Request $request, FeeType $feeType): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $feeType->update(['is_active' => true]);

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'ACTIVATE',
            'entityType' => 'FeeType',
            'entityId' => $feeType->id,
            'newValues' => ['isActive' => true],
        ]);

        $bulkEligible = in_array($feeType->category, self::COHORT_CATEGORIES, true)
            || (in_array($feeType->category, ['HOSTEL', 'OTHER'], true) && $feeType->is_mandatory);

        if (!$bulkEligible) {
            return response()->json([
                'feeTypeId' => $feeType->id,
                'jobId' => null,
                'eligibleStudentCount' => 0,
                'status' => 'DONE',
            ], Response::HTTP_ACCEPTED);
        }

        $eligibleCount = $this->generator->eligibleStudentCount($feeType);

        /** @var FeeGenerationJob $job */
        $job = FeeGenerationJob::query()->create([
            'fee_type_id' => $feeType->id,
            'status' => 'QUEUED',
            'eligible_count' => $eligibleCount,
        ]);

        try {
            $this->generator->runBulkGeneration($feeType, $job);
        } catch (\Throwable $e) {
            $job->update(['status' => 'FAILED', 'error' => $e->getMessage()]);
        }

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'GENERATE',
            'entityType' => 'FeeType',
            'entityId' => $feeType->id,
            'newValues' => $job->fresh()->only(['status', 'eligible_count', 'created_count', 'skipped_count']),
        ]);

        return response()->json([
            'feeTypeId' => $feeType->id,
            'jobId' => $job->id,
            'eligibleStudentCount' => $eligibleCount,
            'status' => $job->fresh()->status,
        ], Response::HTTP_ACCEPTED);
    }

    public function deactivate(Request $request, FeeType $feeType): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $feeType->update(['is_active' => false]);

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'DEACTIVATE',
            'entityType' => 'FeeType',
            'entityId' => $feeType->id,
            'newValues' => ['isActive' => false],
        ]);

        return response()->json(['data' => $this->serialize($feeType->fresh())]);
    }

    public function generationStatus(Request $request, FeeType $feeType): JsonResponse
    {
        $this->requireAdmin($request);

        /** @var FeeGenerationJob|null $job */
        $job = FeeGenerationJob::query()->where('fee_type_id', $feeType->id)->orderByDesc('id')->first();

        abort_if($job === null, Response::HTTP_NOT_FOUND, 'No generation job found for this fee type.');

        return response()->json(['data' => [
            'feeTypeId' => $feeType->id,
            'jobId' => $job->id,
            'status' => $job->status,
            'eligibleCount' => $job->eligible_count,
            'processedCount' => $job->processed_count,
            'createdCount' => $job->created_count,
            'skippedCount' => $job->skipped_count,
            'error' => $job->error,
        ]]);
    }

    /** GET /fees/types/{feeType}/transfer-preview?toFeeTypeId= (2026-11-28, super admin) */
    public function transferPreview(Request $request, FeeType $feeType): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $to = FeeType::query()->findOrFail((int) $request->validate(['toFeeTypeId' => ['required', 'integer']])['toFeeTypeId']);

        return response()->json(['data' => app(\App\Modules\Fee\Services\FeeTypeTransferService::class)->preview($feeType, $to)]);
    }

    /** POST /fees/types/{feeType}/transfer { toFeeTypeId, deleteAfter } (2026-11-28, super admin) */
    public function transfer(\App\Modules\Fee\Requests\TransferFeeTypeRequest $request, FeeType $feeType): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $d = $request->validated();
        $to = FeeType::query()->findOrFail((int) $d['toFeeTypeId']);

        return response()->json(['data' => app(\App\Modules\Fee\Services\FeeTypeTransferService::class)->apply($feeType, $to, (bool) ($d['deleteAfter'] ?? false), $actor)]);
    }

    public function destroy(Request $request, FeeType $feeType): JsonResponse
    {
        $admin = $this->requireAdmin($request);

        abort_if(
            Invoice::query()->where('fee_type_id', $feeType->id)->exists(),
            Response::HTTP_CONFLICT,
            'Cannot delete a fee type with existing invoices: move them to another fee type first (Move records), or deactivate it.'
        );

        $this->audit->log([
            'userId' => $admin->id,
            'action' => 'DELETE',
            'entityType' => 'FeeType',
            'entityId' => $feeType->id,
            'oldValues' => $feeType->only(['name', 'category', 'amount']),
        ]);

        $feeType->delete();

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    private function serialize(FeeType $f): array
    {
        return [
            'id' => $f->id,
            'name' => $f->name,
            'description' => $f->description,
            'category' => $f->category,
            'amount' => number_format((float) $f->amount, 2, '.', ''),
            'currency' => 'NGN',
            'slug' => \Illuminate\Support\Str::slug($f->name),
            'sessionId' => $f->session_id,
            'programId' => $f->program_id,
            'levelId' => $f->level_id,
            'majorProgramId' => $f->major_program_id,
            'studentType' => $f->student_type,
            'isMandatory' => $f->is_mandatory,
            'allowInstallments' => $f->allow_installments,
            'isRecurring' => $f->is_recurring,
            'isActive' => $f->is_active,
            // This fee's own Credo Service ID; null = the gateway's default (2026-11-25).
            'credoServiceCode' => $f->credo_service_code,
            'defaultDueDate' => optional($f->default_due_date)?->toDateString(),
            'createdAt' => optional($f->created_at)?->toISOString(),
        ];
    }
}
