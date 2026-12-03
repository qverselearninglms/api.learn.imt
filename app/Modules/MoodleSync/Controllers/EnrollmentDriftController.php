<?php

namespace App\Modules\MoodleSync\Controllers;

use App\Http\Controllers\Controller;
use App\Models\MoodleSync\MoodleEnrollmentDrift;
use App\Modules\MoodleSync\Controllers\Concerns\AuthorizesMoodleSync;
use App\Modules\MoodleSync\Requests\DriftReasonRequest;
use App\Modules\MoodleSync\Requests\ListDriftRequest;
use App\Modules\MoodleSync\Services\EnrollmentDriftService;
use App\Modules\MoodleSync\Support\LmsOnlyEnrollments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** ENROLLMENT_DRIFT.md — permissions per §6: view-ish reads use moodle-sync.view, check/scan use moodle-sync.pull, re-enroll uses moodle-sync.push, unenrol/dismiss/reopen use the new moodle-sync.drift.resolve. */
class EnrollmentDriftController extends Controller
{
    use AuthorizesMoodleSync;

    public function __construct(private readonly EnrollmentDriftService $drift)
    {
    }

    public function checkCourse(Request $request, int $moodleCourseId): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.pull');

        return response()->json(['data' => $this->drift->checkCourse($moodleCourseId, $admin)]);
    }

    public function startScan(Request $request): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.pull');

        return response()->json(['data' => $this->drift->startScan($admin)], Response::HTTP_ACCEPTED);
    }

    public function scanStatus(Request $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'moodle-sync.view');

        return response()->json(['data' => $this->drift->scanStatus()]);
    }

    public function index(ListDriftRequest $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'moodle-sync.view');

        $paginator = $this->drift->list($request->validated());

        return response()->json([
            'data' => collect($paginator->items())->map(fn (MoodleEnrollmentDrift $d) => $this->drift->serialize($d))->values()->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'moodle-sync.view');

        return response()->json(['data' => $this->drift->summary()]);
    }

    public function reEnroll(Request $request, int $id): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.push');

        return response()->json(['data' => $this->drift->serialize($this->drift->reEnroll($id, $admin))]);
    }

    public function unenrol(DriftReasonRequest $request, int $id): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.drift.resolve');

        return response()->json(['data' => $this->drift->serialize($this->drift->unenrol($id, $request->validated('reason'), $admin))]);
    }

    public function dismiss(DriftReasonRequest $request, int $id): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.drift.resolve');

        return response()->json(['data' => $this->drift->serialize($this->drift->dismiss($id, $request->validated('reason'), $admin))]);
    }

    public function reopen(Request $request, int $id): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.drift.resolve');

        return response()->json(['data' => $this->drift->serialize($this->drift->reopen($id, $admin))]);
    }

    /** GET /moodle-sync/enrollments/drift/lms-only — every "Only in LMS" row next to the portal, with its cause. */
    public function lmsOnlyReport(Request $request, LmsOnlyEnrollments $report): JsonResponse
    {
        $this->requireAdminOrPermission($request, 'moodle-sync.view');
        $data = $request->validate(['status' => ['nullable', 'array'], 'status.*' => ['in:OPEN,DISMISSED,RESOLVED']]);

        return response()->json(['data' => $report->report($data['status'] ?? ['OPEN', 'DISMISSED'])]);
    }

    /** POST /moodle-sync/enrollments/drift/lms-only/match — preview (apply=false) or apply the safe matches. */
    public function lmsOnlyMatch(Request $request, LmsOnlyEnrollments $report): JsonResponse
    {
        $admin = $this->requireAdminOrPermission($request, 'moodle-sync.drift.resolve');
        $data = $request->validate([
            'apply' => ['required', 'boolean'],
            'driftIds' => ['nullable', 'array', 'max:5000'],
            'driftIds.*' => ['integer'],
        ]);

        return response()->json(['data' => $report->match($data['driftIds'] ?? null, (bool) $data['apply'], $admin)]);
    }
}
