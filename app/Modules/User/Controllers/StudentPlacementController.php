<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\Academic\Program;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\User\Requests\ImportPlacementRequest;
use App\Modules\User\Requests\UpdatePlacementRequest;
use App\Modules\User\Services\StudentHistoryService;
use App\Modules\User\Services\StudentPlacementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * A student's placement and history (2026-11-26): where they belong (level,
 * admission session, programme, ...) and what they did each session.
 * Admins, within their major programmes.
 */
class StudentPlacementController extends BaseUserController
{
    use ScopesByMajorProgram;

    public function __construct(
        private readonly StudentPlacementService $placement,
        private readonly StudentHistoryService $history,
    ) {}

    /** GET /users/students/{student}/placement */
    public function show(Request $request, Student $student): JsonResponse
    {
        $this->guard($request, $student);

        return response()->json(['data' => $this->payload($student)]);
    }

    /** PUT /users/students/{student}/placement { levelNumber?, entrySessionId?, programId?, entryMode?, modeOfStudy?, status?, matricNumber?, oldRegNumber?, reason } */
    public function update(UpdatePlacementRequest $request, Student $student): JsonResponse
    {
        $actor = $this->guard($request, $student);
        $v = $request->validated();
        if (isset($v['programId'])) {
            $this->assertMajorProgramInScope($actor, Program::query()->whereKey($v['programId'])->value('major_program_id'));
        }
        $changes = array_intersect_key($v, array_flip(StudentPlacementService::FIELDS));
        $diff = $this->placement->update($student, $changes, $v['reason'], $actor->id);

        return response()->json(['data' => $this->payload($student) + ['changed' => $diff]]);
    }

    /** POST /users/students/{student}/history/rebuild */
    public function rebuild(Request $request, Student $student): JsonResponse
    {
        $actor = $this->guard($request, $student);
        try {
            $result = $this->history->rebuild($student, $actor->id);
        } catch (HttpException $e) {
            throw $e;
        } catch (Throwable $e) {
            report($e);
            abort(503, 'Moodle could not be read: '.$e->getMessage());
        }

        return response()->json(['data' => $result + ['placement' => $this->payload($student)]]);
    }

    /** POST /users/students/placement/import (multipart: file, apply?, reason?) */
    public function import(ImportPlacementRequest $request): JsonResponse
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

        return response()->json(['data' => $this->placement->import(
            $request->file('file'), (bool) ($v['apply'] ?? false), (string) (($v['reason'] ?? null) ?: 'Placement CSV'), $actor->id, $inScope
        )]);
    }

    /**
     * GET /users/students/placement/export?majorProgramId=&level= (2026-11-28):
     * every student's current placement as a CSV in the import's own format,
     * to edit and upload back. admission_session is filled only where an
     * admin set it, so uploading the file unedited changes nothing
     * (current_admission_session shows it, and the import ignores it).
     */
    public function export(Request $request): \Symfony\Component\HttpFoundation\StreamedResponse
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);
        $scope = $this->resolveMajorProgramScopeIds($actor, $request);
        $level = $request->filled('level') ? $request->integer('level') : null;
        $terms = app(\App\Modules\Academic\Services\ActiveTermResolver::class);

        $query = Student::query()->with(['user', 'program', 'currentLevel'])
            ->when($scope !== null, fn ($q) => $q->whereHas('program', fn ($p) => $p->whereIn('major_program_id', $scope ?: [0])))
            ->when($level !== null, fn ($q) => $q->whereHas('currentLevel', fn ($l) => $l->where('numeric_value', $level)));

        return response()->streamDownload(function () use ($query, $terms) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['student', 'name', 'email', 'level', 'admission_session', 'current_admission_session', 'programme', 'entry_mode', 'mode_of_study', 'status', 'matric_number', 'old_reg_number']);
            $query->orderBy('id')->chunkById(500, function ($students) use ($out, $terms) {
                foreach ($students as $s) {
                    $entry = $terms->entrySession($s);
                    fputcsv($out, [
                        $s->matric_number ?: $s->user?->email,
                        trim(($s->user?->first_name ?? '').' '.($s->user?->last_name ?? '')),
                        $s->user?->email,
                        $s->currentLevel?->numeric_value,
                        $s->getAttribute('entry_session_id') !== null ? $entry?->name : '',
                        $entry?->name,
                        $s->program?->code,
                        $s->entry_mode,
                        $s->mode_of_study,
                        $s->status,
                        $s->matric_number,
                        $s->old_reg_number,
                    ]);
                }
            });
            fclose($out);
        }, 'student-placement-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function guard(Request $request, Student $student): User
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);
        $student->loadMissing('program');
        $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);

        return $actor;
    }

    /** @return array<string, mixed> */
    private function payload(Student $student): array
    {
        return $this->placement->show($student) + ['history' => $this->history->history($student)];
    }
}
