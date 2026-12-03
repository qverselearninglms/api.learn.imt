<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\RelinkMoodleAccountRequest;
use App\Modules\MoodleSync\Services\MoodleAccountService;
use App\Modules\MoodleSync\Services\MoodleRoleResolver;
use App\Modules\MoodleSync\Services\MoodleSetupCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Moodle setup check and a person's Moodle account (2026-11-25), admin and
 * super admin. The check reads Moodle and changes nothing; linking changes
 * which Moodle account a person is enrolled into and signs in to.
 */
class MoodleSetupController extends Controller
{
    use AuthorizesMoodleSync;

    /** GET /moodle-sync/setup-check */
    public function check(Request $request, MoodleSetupCheckService $checks, MoodleRoleResolver $roles): JsonResponse
    {
        $this->requireAdmin($request);
        $roles->forget(); // a fresh look: roles may have just been changed in Moodle

        return response()->json(['data' => $checks->run()]);
    }

    /** GET /moodle-sync/accounts?search= (email, username or matric number) */
    public function account(Request $request, MoodleAccountService $accounts): JsonResponse
    {
        $this->requireAdmin($request);

        return response()->json(['data' => $accounts->check($request->string('search')->toString())]);
    }

    /** POST /moodle-sync/accounts/{userId}/link { moodleUserId } */
    public function link(RelinkMoodleAccountRequest $request, int $userId, MoodleAccountService $accounts): JsonResponse
    {
        $actor = $this->requireAdmin($request);
        $user = User::query()->findOrFail($userId);

        return response()->json(['data' => $accounts->relink($user, (int) $request->validated()['moodleUserId'], $actor)]);
    }
}
