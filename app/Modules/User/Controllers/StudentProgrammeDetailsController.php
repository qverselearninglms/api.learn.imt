<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Modules\User\Requests\FillProgrammeDetailsRequest;
use App\Modules\User\Services\StudentProgrammeDetailsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Students with missing programme details (2026-11-26): no programme choice,
 * or one without programme, entry mode, study mode or session, or no
 * admission session. Admins, within their major programmes.
 */
class StudentProgrammeDetailsController extends BaseUserController
{
    use ScopesByMajorProgram;

    public function __construct(private readonly StudentProgrammeDetailsService $details) {}

    /** GET /users/students/programme-details?search=&missing=&all=0&majorProgramId=&page=&perPage= */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);
        $missing = $request->filled('missing') ? $request->string('missing')->toString() : null;

        return response()->json(['data' => $this->details->list(
            $request->filled('search') ? $request->string('search')->toString() : null,
            $missing,
            ! $request->boolean('all'),
            $this->resolveMajorProgramScopeIds($actor, $request),
            max(1, $request->integer('page', 1)),
            min(200, max(10, $request->integer('perPage', 50))),
        )]);
    }

    /** POST /users/students/programme-details/fill { studentIds[], programId?, entryMode?, studyMode?, sessionId?, overwrite?, reason } */
    public function fill(FillProgrammeDetailsRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);
        $v = $request->validated();
        $inScope = function (?int $mp) use ($actor): bool {
            try {
                $this->assertMajorProgramInScope($actor, $mp);

                return true;
            } catch (Throwable) {
                return false;
            }
        };

        return response()->json(['data' => $this->details->fill(
            array_map('intval', $v['studentIds']),
            array_intersect_key($v, array_flip(['programId', 'entryMode', 'studyMode', 'sessionId'])),
            (bool) ($v['overwrite'] ?? false),
            $v['reason'],
            $actor->id,
            $inScope,
        )]);
    }
}
