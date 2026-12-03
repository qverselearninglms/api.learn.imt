<?php

namespace App\Modules\Fee\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Payment\Payment;
use App\Models\User;
use App\Modules\Fee\Services\PaymentCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Payment checks page (super admin only, 2026-11-18). */
class PaymentCheckController extends Controller
{
    public function __construct(private readonly PaymentCheckService $checks)
    {
    }

    public function summary(Request $request): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['data' => $this->checks->summary()]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        $filter = in_array($request->query('filter'), PaymentCheckService::FILTERS, true) ? $request->query('filter') : 'problems';

        return response()->json($this->checks->list($filter, max(1, (int) $request->query('page', 1)), $request->query('search')));
    }

    public function check(Request $request, Payment $payment): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['data' => $this->checks->check($payment)]);
    }

    /** Can Credo be reached with the live key (2026-11-19)? */
    public function credoStatus(Request $request): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['data' => $this->checks->credoStatus()]);
    }

    public function recheckUnmatched(Request $request): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $n = $this->checks->resetUnmatchedLegacy($actor);

        return response()->json(['data' => ['reset' => $n, 'message' => "$n old-portal payment(s) will be checked with Credo again."]]);
    }

    public function setReference(Request $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $data = $request->validate(['reference' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9_\-.]+$/']]);

        return response()->json(['data' => $this->checks->setReference($payment, $data['reference'], $actor)]);
    }

    public function confirm(Request $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $data = $request->validate(['note' => ['required', 'string', 'min:5', 'max:400']]);

        return response()->json(['data' => $this->checks->confirmManually($payment, $data['note'], $actor)]);
    }

    /** POST /fees/payment-checks/{payment}/session { sessionId|null } (2026-11-25): set the payment's session by hand. */
    public function setSession(\App\Modules\Fee\Requests\PaymentSessionRequest $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $id = $request->validated()['sessionId'] ?? null;

        return response()->json(['data' => $this->checks->setSession($payment, $id !== null ? (int) $id : null, $actor)]);
    }

    /** POST /fees/payment-checks/{payment}/move { sessionId } (2026-11-29): onto that session's invoice. */
    public function move(\App\Modules\Fee\Requests\MovePaymentRequest $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => $this->checks->moveToSession($payment, (int) $request->validated()['sessionId'], $actor)]);
    }

    /** POST /fees/payment-checks/{payment}/reduce { amount, reason } (2026-12-01): a LEGACY-ADJ only. */
    public function reduce(\App\Modules\Fee\Requests\ReduceAdjustmentRequest $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $d = $request->validated();

        return response()->json(['data' => $this->checks->reduceAdjustment($payment, (float) $d['amount'], $d['reason'], $actor)]);
    }

    /** POST /fees/payment-checks/{payment}/unconfirm { reason? } (2026-11-25) */
    public function unconfirm(\App\Modules\Fee\Requests\UndoPaymentConfirmationRequest $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => $this->checks->undoManualConfirmation($payment, $request->validated()['reason'] ?? null, $actor)]);
    }

    /** Checks the next batch; the page calls it again until nothing is left. */
    public function checkBatch(Request $request): JsonResponse
    {
        $this->superAdmin($request);
        @set_time_limit(120);

        return response()->json(['data' => $this->checks->checkBatch(min(100, max(1, (int) $request->input('limit', 40))))]);
    }

    /** POST /fees/payment-checks/{payment}/delete { reason } (2026-11-26): any payment, with a reason. */
    public function destroyPayment(\App\Modules\Fee\Requests\DeletePaymentRequest $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => ['message' => $this->checks->deletePayment($payment, $request->validated()['reason'], $actor)]]);
    }

    public function destroyTest(Request $request, Payment $payment): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => ['message' => $this->checks->deleteTest($payment, $actor)]]);
    }

    public function destroyAllTest(Request $request): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $n = $this->checks->deleteAllTest($actor);

        return response()->json(['data' => ['deleted' => $n, 'message' => "$n test payment(s) deleted; their invoices were updated."]]);
    }

    /** The old portal's payment_logs file (2026-11-19): latest upload and its matching. */
    public function oldLog(Request $request, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['data' => $log->current()]);
    }

    public function uploadOldLog(Request $request, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $request->validate(['file' => ['required', 'file', 'max:51200']], ['file.max' => 'The file is larger than 50 MB.']);

        return response()->json(['data' => $log->upload($request->file('file'), $actor)]);
    }

    public function applyOldLog(Request $request, int $upload, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => $log->apply($upload, $actor)]);
    }

    public function decideOldLog(Request $request, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:255'],
            'action' => ['required', 'in:PERSON,ADD_ANYWAY,CLEAR'],
            'person' => ['required_if:action,PERSON', 'nullable', 'string', 'max:255'],
            'note' => ['required_if:action,ADD_ANYWAY', 'nullable', 'string', 'min:5', 'max:400'],
        ], ['note.required_if' => 'Say what Credo showed (for example: "Credo shows both payments; second installment").', 'person.required_if' => 'Enter the email or reg number of the person to credit.']);

        return response()->json(['data' => $log->saveDecision($data['reference'], $data['action'], $data['person'] ?? null, $data['note'] ?? null, $actor)]);
    }

    /** GET /fees/payment-checks/old-log/applied: every receipt this tool applied that is still recorded (2026-11-25). */
    public function appliedOldLog(Request $request, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['data' => $log->appliedReceipts()]);
    }

    /** POST /fees/payment-checks/old-log/undo { paymentIds } (2026-11-25) */
    public function undoManyOldLog(\App\Modules\Fee\Requests\UndoOldPaymentLogRequest $request, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $result = $log->undoMany(array_map('intval', $request->validated()['paymentIds']), $actor);

        return response()->json(['data' => $result + ['state' => $log->current(), 'applied' => $log->appliedReceipts()]]);
    }

    // ---- Credo export audit (2026-11-25): Credo's transactions export against the portal's payments.

    /** GET /fees/payment-checks/credo-export */
    public function credoExport(Request $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $this->superAdmin($request);

        return response()->json(['data' => $audit->current()]);
    }

    /** POST /fees/payment-checks/credo-export (multipart file): uploading changes nothing. */
    public function uploadCredoExport(Request $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $request->validate(['file' => ['required', 'file', 'max:20480']], ['file.max' => 'The file is larger than 20 MB.']);

        return response()->json(['data' => $audit->upload($request->file('file'), $actor)]);
    }

    /** POST /fees/payment-checks/credo-export/add { items: [{ transRef, invoiceId }] } */
    public function addFromCredoExport(\App\Modules\Fee\Requests\CredoExportAddRequest $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $result = $audit->add($request->validated()['items'], $actor);

        return response()->json(['data' => $result + ['state' => $audit->current()]]);
    }

    /** POST /fees/payment-checks/credo-export/skip { transRefs } */
    public function skipCredoExport(\App\Modules\Fee\Requests\CredoExportRefsRequest $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $n = $audit->skip($request->validated()['transRefs'], $actor);

        return response()->json(['data' => ['skipped' => $n, 'state' => $audit->current()]]);
    }

    /** POST /fees/payment-checks/credo-export/reopen-rows { transRefs }: undo a Skip. */
    public function reopenCredoRows(\App\Modules\Fee\Requests\CredoExportRefsRequest $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $audit->reopen('CREDO_ROW', $request->validated()['transRefs'], $actor);

        return response()->json(['data' => ['state' => $audit->current()]]);
    }

    /** POST /fees/payment-checks/credo-export/keep { paymentIds } */
    public function keepNotOnCredo(\App\Modules\Fee\Requests\CredoExportPaymentIdsRequest $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $n = $audit->keep(array_map('intval', $request->validated()['paymentIds']), $actor);

        return response()->json(['data' => ['kept' => $n, 'state' => $audit->current()]]);
    }

    /** POST /fees/payment-checks/credo-export/reopen-payments { paymentIds }: undo a Keep. */
    public function reopenNotOnCredo(\App\Modules\Fee\Requests\CredoExportPaymentIdsRequest $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $audit->reopen('PORTAL_PAYMENT', array_map('strval', $request->validated()['paymentIds']), $actor);

        return response()->json(['data' => ['state' => $audit->current()]]);
    }

    /** POST /fees/payment-checks/credo-export/delete { paymentIds }: only payments on the "Not on Credo" list. */
    public function deleteNotOnCredo(\App\Modules\Fee\Requests\CredoExportPaymentIdsRequest $request, \App\Modules\Fee\Services\CredoExportAuditService $audit): JsonResponse
    {
        $actor = $this->superAdmin($request);
        $result = $audit->delete(array_map('intval', $request->validated()['paymentIds']), $actor);

        return response()->json(['data' => $result + ['state' => $audit->current()]]);
    }

    public function undoOldLog(Request $request, int $payment, \App\Modules\Fee\Services\OldPaymentLogService $log): JsonResponse
    {
        $actor = $this->superAdmin($request);

        return response()->json(['data' => $log->undo($payment, $actor)]);
    }

    private function superAdmin(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);
        $user->loadMissing('roles');
        abort_unless($user->roles->contains(fn ($r) => strtolower($r->name) === 'super_admin'), 403, 'Only a super admin can use Payment checks.');

        return $user;
    }
}
