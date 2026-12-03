<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\UpdateMoodleLoginPageRequest;
use App\Modules\MoodleSync\Services\MoodleLoginPageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Moodle's Alternate login URL (2026-11-26). Super admin only. */
class MoodleLoginPageController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly MoodleLoginPageService $loginPage) {}

    /** GET /moodle-sync/login-page */
    public function show(Request $request): JsonResponse
    {
        $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->loginPage->show()]);
    }

    /** PUT /moodle-sync/login-page { alternateLoginUrl: string|null } (null or "" removes it) */
    public function update(UpdateMoodleLoginPageRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->loginPage->update($request->validated()['alternateLoginUrl'] ?? null, $actor)]);
    }

    /** PUT /moodle-sync/login-page/logout-redirect { logoutRedirectUrl: string|null } (2026-11-27; null or "" removes it) */
    public function updateLogoutRedirect(\App\Modules\MoodleSync\Requests\UpdateMoodleLogoutRedirectRequest $request): JsonResponse
    {
        $actor = $this->requireSuperAdmin($request);

        return response()->json(['data' => $this->loginPage->updateLogoutRedirect($request->validated()['logoutRedirectUrl'] ?? null, $actor)]);
    }

    private function requireSuperAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['super_admin']), Response::HTTP_FORBIDDEN, 'Only a super admin can change Moodle\'s login page.');

        return $user;
    }
}
