<?php

namespace App\Modules\User\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Models\User;
use App\Models\User\Student;
use App\Models\User\StudentDeferment;
use App\Modules\User\Exceptions\UserException;
use App\Modules\User\Requests\ApplyDefermentRequest;
use App\Modules\User\Requests\DecideDefermentRequest;
use App\Modules\User\Services\DefermentService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Deferment of admission (2026-12-03): students apply and cancel; admins,
 * within their major programmes, approve or reject.
 */
class DefermentController extends BaseUserController
{
    use ScopesByMajorProgram;

    public function __construct(private readonly DefermentService $deferments) {}

    /** GET /users/students/me/deferment */
    public function mine(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->deferments->mine($this->me($request))]);
    }

    /** POST /users/students/me/deferment { targetYear, reasonCategory, reason } */
    public function apply(ApplyDefermentRequest $request): JsonResponse
    {
        $record = $this->deferments->apply($this->me($request), $request->safe()->only(['targetYear', 'reasonCategory', 'reason']), $request->file('documents', []));

        return response()->json(['data' => $this->deferments->entry($record)], 201);
    }

    /** POST /users/students/me/deferment/{deferment}/cancel */
    public function cancel(Request $request, int $deferment): JsonResponse
    {
        $record = $this->deferments->cancel(StudentDeferment::query()->findOrFail($deferment), $this->me($request));

        return response()->json(['data' => $this->deferments->entry($record)]);
    }

    /** POST /users/students/me/deferment/{deferment}/documents (multipart documents[]) */
    public function addDocuments(Request $request, int $deferment): JsonResponse
    {
        $request->validate([
            'documents' => ['required', 'array', 'min:1', 'max:'.DefermentService::MAX_DOCUMENTS],
            'documents.*' => ['file', 'mimes:pdf,jpg,jpeg,png,webp', 'max:5120'],
        ], [
            'documents.*.mimes' => 'Documents must be PDF or image files (JPG, PNG, WEBP).',
            'documents.*.max' => 'Each document must be 5 MB or smaller.',
        ]);
        $record = $this->deferments->addDocuments(StudentDeferment::query()->findOrFail($deferment), $this->me($request), $request->file('documents', []));

        return response()->json(['data' => $this->deferments->entry($record)]);
    }

    /** GET /users/students/deferments/{deferment}/documents/{document}/download: the student who sent it, or an admin. */
    public function download(Request $request, int $deferment, int $document): \Symfony\Component\HttpFoundation\Response
    {
        $actor = $this->actor($request);
        $record = StudentDeferment::query()->findOrFail($deferment);
        $doc = $record->documents()->whereKey($document)->firstOrFail();
        $student = Student::query()->with('program')->findOrFail($record->student_id);
        if ((int) $student->user_id !== (int) $actor->id) {
            $this->requireRoles($actor, ['admin']);
            $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);
        }
        if (\App\Modules\Document\Services\DocumentStorage::isUrl($doc->file_path)) {
            return redirect()->away($doc->file_path);
        }
        $disk = \Illuminate\Support\Facades\Storage::disk(config('filesystems.documents'));
        abort_unless($disk->exists($doc->file_path), 404, 'File not found.');

        return $disk->download($doc->file_path, $doc->file_name);
    }

    /** GET /users/students/deferments?status=&search=&majorProgramId= */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->admin($request);
        $request->validate([
            'status' => ['nullable', Rule::in(DefermentService::STATUSES)],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $this->deferments->list(
            $this->resolveMajorProgramScopeIds($actor, $request), $request->query('status'), $request->query('search')
        )]);
    }

    /** POST /users/students/deferments/{deferment}/approve { note? } */
    public function approve(DecideDefermentRequest $request, int $deferment): JsonResponse
    {
        [$record, $actor] = $this->scoped($request, $deferment);

        return response()->json(['data' => $this->deferments->entry(
            $this->deferments->approve($record, $actor, $request->validated()['note'] ?? null)
        )]);
    }

    /** POST /users/students/deferments/{deferment}/reject { note } */
    public function reject(DecideDefermentRequest $request, int $deferment): JsonResponse
    {
        [$record, $actor] = $this->scoped($request, $deferment);

        return response()->json(['data' => $this->deferments->entry(
            $this->deferments->reject($record, $actor, (string) $request->validated()['note'])
        )]);
    }

    private function me(Request $request): Student
    {
        $student = Student::query()->where('user_id', $this->actor($request)->id)->first();
        if ($student === null) {
            throw UserException::make('NOT_A_STUDENT', 'Only students can apply to defer their admission.', 403);
        }

        return $student;
    }

    private function admin(Request $request): User
    {
        $actor = $this->actor($request);
        $this->requireRoles($actor, ['admin']);

        return $actor;
    }

    /** @return array{0: StudentDeferment, 1: User} */
    private function scoped(Request $request, int $id): array
    {
        $actor = $this->admin($request);
        $record = StudentDeferment::query()->findOrFail($id);
        $student = Student::query()->with('program')->findOrFail($record->student_id);
        $this->assertMajorProgramInScope($actor, $student->program?->major_program_id);

        return [$record, $actor];
    }
}
