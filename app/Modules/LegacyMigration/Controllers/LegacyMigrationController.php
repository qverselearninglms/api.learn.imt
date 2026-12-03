<?php

namespace App\Modules\LegacyMigration\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\LegacyMigration\Exceptions\LegacyMigrationException;
use App\Modules\LegacyMigration\Requests\ResolveIssueRequest;
use App\Modules\LegacyMigration\Requests\StartRunRequest;
use App\Modules\LegacyMigration\Services\LegacyMigrationService;
use App\Modules\LegacyMigration\Services\LegacyRunReverter;
use App\Models\LegacyMigration\LegacyMigrationRun;
use Illuminate\Database\QueryException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Super admin screen for the odl.esut.api -> this app migration
 * (docs/legacy-migration/API_CONTRACT.md). super_admin only, enforced here
 * on every action, like InstanceResetController.
 */
class LegacyMigrationController extends Controller
{
    public function __construct(
        private readonly LegacyMigrationService $service,
        private readonly LegacyRunReverter $reverter,
    ) {
    }

    /** GET /runs/{id}/revert-preview: what reverting this run would delete, or why it cannot. */
    public function revertPreview(Request $request, int $id): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->reverter->preview(LegacyMigrationRun::query()->findOrFail($id))]);
    }

    /** POST /runs/{id}/revert: delete the records this run created. */
    public function revertRun(Request $request, int $id): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $run = LegacyMigrationRun::query()->findOrFail($id);

        try {
            $this->reverter->revert($run, $actor);
        } catch (HttpException $e) {
            throw new LegacyMigrationException('NOT_REVERTIBLE', $e->getMessage(), [], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (QueryException $e) {
            report($e);
            throw new LegacyMigrationException('REVERT_FAILED', 'Nothing was deleted: the database refused one of the deletes (' . ($e->errorInfo[2] ?? $e->getMessage()) . ').', [], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return response()->json(['data' => $this->service->runSummary($run->refresh()->load('startedBy', 'revertedBy'))]);
    }

    public function overview(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->overview()]);
    }

    public function startRun(StartRunRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $v = $request->validated();
        $run = $this->service->start($actor, $v['step'], (bool) $v['dryRun'], isset($v['limit']) ? (int) $v['limit'] : null, $v['confirmation'] ?? null);

        return response()->json(['data' => $this->service->runSummary($run->load('startedBy'))], Response::HTTP_ACCEPTED)
            ->header('Location', '/api/v1/system/legacy-migration/runs/' . $run->id);
    }

    /** POST /runs/selected: migrate only these people (Students, Applicants, Payments). */
    public function startSelectedRun(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $v = $request->validate([
            'emails' => ['required', 'array', 'min:1', 'max:5000'],
            'emails.*' => ['string', 'max:255'],
            'dryRun' => ['required', 'boolean'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);
        $run = $this->service->startSelected($actor, $v['emails'], (bool) $v['dryRun'], $v['label'] ?? null);

        return response()->json(['data' => $this->service->runSummary($run->load('startedBy'))], Response::HTTP_ACCEPTED)
            ->header('Location', '/api/v1/system/legacy-migration/runs/' . $run->id);
    }

    public function listRuns(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json($this->service->listRuns(max(1, (int) $request->query('page', 1)), $request->query('step') ?: null));
    }

    public function showRun(Request $request, int $id): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->showRun($id, max(0, (int) $request->query('afterLine', 0)))]);
    }

    public function cancelRun(Request $request, int $id): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->runSummary($this->service->cancel($id)->load('startedBy'))]);
    }

    public function issues(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $filters = $request->only(['step', 'severity', 'resolved', 'search', 'runId']);

        return response()->json($this->service->issues($filters, max(1, (int) $request->query('page', 1))));
    }

    public function resolveIssue(ResolveIssueRequest $request, int $id): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->resolveIssue($id, $request->validated('note'), $actor)]);
    }

    /** POST /issues/{id}/actions/{key}: GIVE_LMS_ACCOUNT or DELETE_ACCOUNT on a Link LMS accounts issue. */
    public function issueAction(Request $request, int $id, string $key): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->runIssueAction($id, $key, $actor, $request)]);
    }

    public function lookup(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $q = trim((string) $request->query('q', ''));
        if ($q === '') {
            throw new LegacyMigrationException('VALIDATION', 'Enter a reg number, email or payment reference.', ['errors' => ['q' => ['Required.']]]);
        }

        return response()->json(['data' => $this->service->lookup($q)]);
    }

    public function schemaCompare(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->schemaCompare($request->boolean('measure', true))]);
    }

    public function paymentsSummary(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->service->paymentsSummary()]);
    }

    /** GET /system/legacy-migration/payments?importStatus=&category=&search=&page=&perPage= (2026-11-29): every archived Credo payment. */
    public function credoPayments(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(app(\App\Modules\LegacyMigration\Services\CredoArchiveService::class)->list($request->only(['importStatus', 'category', 'search', 'page', 'perPage'])));
    }

    /** POST /system/legacy-migration/payments/{id}/query (2026-11-29): ask Credo who paid; suggest person, fee and session. */
    public function queryCredoPayment(Request $request, int $id): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\CredoArchiveService::class)->query($id)]);
    }

    /** POST /system/legacy-migration/payments/remove-duplicates (2026-11-29). */
    public function removeDuplicateCredoPayments(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\CredoArchiveService::class)->removeDuplicates($actor)]);
    }

    /** GET /system/legacy-migration/history-repair (2026-11-29): what the repair would do (run and rolled back). */
    public function historyRepairPreview(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\HistoryRepairService::class)->run(false, $actor)]);
    }

    /** POST /system/legacy-migration/history-repair (2026-11-29). */
    public function historyRepairApply(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\HistoryRepairService::class)->run(true, $actor)]);
    }

    /** GET /system/legacy-migration/application-forms (2026-12-02): old forms vs applications here (preview, rolled back). */
    public function applicationFormsPreview(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\ApplicationFormBackfillService::class)->run(false, $actor)]);
    }

    /** POST /system/legacy-migration/application-forms (2026-12-02): make the missing applications. */
    public function applicationFormsApply(Request $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\ApplicationFormBackfillService::class)->run(true, $actor)]);
    }

    /** POST /system/legacy-migration/accounts/merge { fromUserId, intoUserId } (2026-11-29). */
    public function mergeAccounts(\App\Modules\LegacyMigration\Requests\MergeAccountRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $d = $request->validated();

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\AccountMergeService::class)
            ->merge((int) $d['fromUserId'], (int) $d['intoUserId'], $actor, $request)]);
    }

    /** POST /system/legacy-migration/links/unlink { userId, legacyTable, legacyId } (2026-11-29). */
    public function unlinkLegacyRow(\App\Modules\LegacyMigration\Requests\UnlinkLegacyRowRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $d = $request->validated();

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\CredoArchiveService::class)
            ->unlink((int) $d['userId'], $d['legacyTable'], (string) $d['legacyId'], $actor)]);
    }

    /** GET /system/legacy-migration/payments/person?email= (2026-11-29): the portal account to credit. */
    public function credoPerson(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);
        $email = (string) $request->validate(['email' => ['required', 'email']])['email'];
        $person = app(\App\Modules\LegacyMigration\Services\CredoArchiveService::class)->person($email);
        abort_if($person === null, Response::HTTP_NOT_FOUND, "No portal account with the email $email.");

        return response()->json(['data' => $person]);
    }

    /** POST /system/legacy-migration/payments/{id}/credit { userId, feeTypeId, sessionId? } (2026-11-29). */
    public function creditCredoPayment(\App\Modules\LegacyMigration\Requests\CreditLegacyPaymentRequest $request, int $id): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);
        $d = $request->validated();

        return response()->json(['data' => app(\App\Modules\LegacyMigration\Services\CredoArchiveService::class)
            ->credit($id, (int) $d['userId'], (int) $d['feeTypeId'], isset($d['sessionId']) ? (int) $d['sessionId'] : null, $actor)]);
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $request->user();
        if (! $user instanceof User) {
            throw new LegacyMigrationException('UNAUTHENTICATED', 'Authentication is required.', [], Response::HTTP_UNAUTHORIZED);
        }
        $user->loadMissing('roles');
        if (! $user->hasAnyRole('super_admin')) {
            throw new LegacyMigrationException('FORBIDDEN', 'Only a super admin may run the legacy migration.', [], Response::HTTP_FORBIDDEN);
        }

        return $user;
    }
}
