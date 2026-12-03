<?php

namespace App\Modules\User\Controllers;

use App\Modules\User\Requests\BulkImportUsersRequest;
use App\Modules\User\Services\UserModuleService;
use Illuminate\Http\JsonResponse;

class BulkImportController extends BaseUserController
{
    public function __construct(private readonly UserModuleService $service) {}

    /**
     * POST /users/bulk-import — superadmin/admin/hod upload a CSV or Excel
     * file to create-or-update User accounts (and, per row `role`, a
     * Student/Lecturer/Staff profile) in bulk. See
     * UserModuleService::bulkImportUsers()'s doc comment for the full
     * per-role behavior and why student rows require a pre-existing
     * account with an accepted admission.
     */
    public function store(BulkImportUsersRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['super_admin', 'admin', 'hod']);

        $payload = $request->validated();
        $emailOptions = [
            'sendWelcomeEmail' => (bool) ($payload['sendWelcomeEmail'] ?? false),
            'loginUrl' => $payload['loginUrl'] ?? null,
            'templateId' => $payload['templateId'] ?? null,
        ];

        $result = $this->service->bulkImportUsers($request->file('file'), $actor, $request, $emailOptions);

        return response()->json(['data' => $result]);
    }
}
