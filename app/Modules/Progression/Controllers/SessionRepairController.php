<?php

namespace App\Modules\Progression\Controllers;

use App\Models\Academic\AcademicSession;
use App\Modules\Progression\Requests\SessionRepairRequest;
use App\Modules\Progression\Services\SessionRepairService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\Response;

/**
 * Session move-on repair (2026-11-28): students left at last session's level
 * after the next session was switched on without moving them
 * (SessionRepairService). Same permission as moving on.
 */
class SessionRepairController extends ProgressionBaseController
{
    public function __construct(private readonly SessionRepairService $repair) {}

    /** GET /session-repair/preview?sourceSessionId=&targetSessionId=&majorProgramId=&cutoff= */
    public function preview(SessionRepairRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.session.lock');
        [$source, $target, $mp, $cutoff] = $this->inputs($request);
        $this->assertMajorProgramInScope($user, $mp);

        return response()->json(['data' => $this->repair->preview($source, $target, $mp, $cutoff)]);
    }

    /** POST /session-repair/apply { sourceSessionId, targetSessionId, majorProgramId?, cutoff?, confirmTargetSessionName } */
    public function apply(SessionRepairRequest $request): JsonResponse
    {
        $user = $this->need($request, 'progression.session.lock');
        [$source, $target, $mp, $cutoff] = $this->inputs($request);
        $this->assertMajorProgramInScope($user, $mp);
        abort_unless(trim((string) ($request->validated()['confirmTargetSessionName'] ?? '')) === $target->name, Response::HTTP_UNPROCESSABLE_ENTITY,
            "Type the session students move into ({$target->name}) to confirm.");

        $override = array_map('intval', (array) ($request->validated()['overrideStudentIds'] ?? []));

        return response()->json(['data' => $this->repair->apply($source, $target, $mp, $cutoff, $user, $override)]);
    }

    /** @return array{0: AcademicSession, 1: AcademicSession, 2: int|null, 3: Carbon|null} */
    private function inputs(SessionRepairRequest $request): array
    {
        $d = $request->validated();
        $source = AcademicSession::query()->findOrFail((int) $d['sourceSessionId']);
        $target = AcademicSession::query()->findOrFail((int) $d['targetSessionId']);
        abort_if($source->id === $target->id, Response::HTTP_UNPROCESSABLE_ENTITY, 'Pick two different sessions.');
        abort_unless($target->start_date > $source->start_date, Response::HTTP_UNPROCESSABLE_ENTITY, 'Students move on into a later session.');
        $mp = isset($d['majorProgramId']) ? (int) $d['majorProgramId'] : ($target->major_program_id ?? $source->major_program_id);
        $cutoff = ! empty($d['cutoff']) ? Carbon::parse($d['cutoff']) : $this->repair->defaultCutoff($target);

        return [$source, $target, $mp !== null ? (int) $mp : null, $cutoff];
    }
}
