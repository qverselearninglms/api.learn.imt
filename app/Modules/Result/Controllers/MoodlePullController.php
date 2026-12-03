<?php

namespace App\Modules\Result\Controllers;

use App\Models\Result\GradePullJob;
use App\Modules\Result\Requests\PullMoodleResultsRequest;
use App\Modules\Result\Services\GradePullService;
use App\Modules\Result\Services\ResultScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Contract C7 "Moodle pull" — POST /results/moodle/pull, GET /results/moodle/pull-jobs[/:id]. */
class MoodlePullController extends ResultBaseController
{
    public function __construct(private readonly GradePullService $pulls, private readonly ResultScope $scope)
    {
    }

    public function start(PullMoodleResultsRequest $request): JsonResponse
    {
        $user = $this->needWrite($request, 'results.sync');
        $p = $request->validated();

        $semesterId = $p['semesterId'] ?? $this->resolveSessionSemesterId((int) $p['academicSessionId']);
        $job = $this->pulls->start($user, $semesterId, $p['majorProgramId'] ?? null, $p['courseOfferingIds'] ?? null);

        return response()->json(['data' => ['jobId' => $job->id, 'offeringsQueued' => $job->offerings_total]], Response::HTTP_ACCEPTED);
    }

    public function show(Request $request, GradePullJob $job): JsonResponse
    {
        $user = $this->needWrite($request, 'results.sync');
        $this->assertVisible($user, $job);

        return response()->json(['data' => $this->serialize($job)]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->needWrite($request, 'results.sync');

        $query = GradePullJob::query()
            ->when($request->filled('semesterId'), fn ($q) => $q->where('semester_id', $request->integer('semesterId')))
            ->when($request->filled('status'), fn ($q) => $q->whereIn('status', array_filter(array_map('trim', explode(',', (string) $request->query('status'))))));

        if (! $this->scope->isAdminLevel($user)) {
            $query->where('requested_by', $user->id);
        } elseif ($user->majorProgramScope() !== 'ALL') {
            $query->whereIn('major_program_id', collect($user->majorProgramScope())->pluck('id'));
        }

        $page = $query->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json(['data' => collect($page->items())->map(fn ($j) => $this->serialize($j))->all(), 'meta' => $this->meta($page)]);
    }

    /** Out-of-scope jobs are 404: a non-admin sees only their own, a scoped admin only their major programs'. */
    private function assertVisible($user, GradePullJob $job): void
    {
        if ($this->scope->isAdminLevel($user)) {
            $mp = $user->majorProgramScope();
            abort_if($mp !== 'ALL' && ! in_array($job->major_program_id, collect($mp)->pluck('id')->all(), true), Response::HTTP_NOT_FOUND, 'Pull job not found.');

            return;
        }
        abort_if($job->requested_by !== $user->id, Response::HTTP_NOT_FOUND, 'Pull job not found.');
    }

    private function serialize(GradePullJob $j): array
    {
        return [
            'id' => $j->id, 'semesterId' => $j->semester_id, 'majorProgramId' => $j->major_program_id, 'status' => $j->status,
            'offeringsTotal' => $j->offerings_total, 'offeringsDone' => $j->offerings_done, 'rowsCreated' => $j->rows_created, 'rowsUpdated' => $j->rows_updated,
            'errors' => array_values($j->error_summary ?? []), 'startedAt' => $j->started_at?->toISOString(), 'finishedAt' => $j->finished_at?->toISOString(),
        ];
    }
}
