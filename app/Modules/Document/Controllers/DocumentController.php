<?php

namespace App\Modules\Document\Controllers;

use App\Http\Controllers\Concerns\ScopesByMajorProgram;
use App\Http\Controllers\Controller;
use App\Models\Document\StudentDocument;
use App\Models\User;
use App\Modules\Document\Requests\RejectDocumentRequest;
use App\Modules\Document\Requests\UpdateDocumentRequest;
use App\Modules\Document\Requests\UploadDocumentRequest;
use App\Modules\Document\Requests\VerifyDocumentRequest;
use App\Modules\Document\Services\DocumentService;
use App\Modules\Document\Services\DocumentStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * document_README.md. CRUD + verify/reject/download for StudentDocument.
 *
 * TO RETRIEVE A DOCUMENT'S URL (frontend or manual testing): every response
 * below that includes a document already has a 'downloadUrl' field
 * (serialize(), below) — always use that, never build one from 'filePath'
 * (an internal storage key, not a real URL). See config/filesystems.php's
 * 'documents' entry for what that URL actually is on 'local' vs
 * 'cloudinary'.
 */
class DocumentController extends Controller
{
    use ScopesByMajorProgram;

    public function __construct(private readonly DocumentService $documents)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->requireStaff($request);

        $query = StudentDocument::query();
        foreach (['studentId' => 'student_id', 'documentType' => 'document_type', 'status' => 'status'] as $input => $column) {
            if ($request->filled($input)) {
                $query->where($column, $request->string($input));
            }
        }

        // Major-Program Scoping, added 2026-09-22 (per-endpoint inventory
        // A36/"Documents" — previously send-only on the frontend with no
        // server-side enforcement at all). A document has no direct
        // program of its own; scoped through its owning student's program,
        // same relation path listStudents() already scopes through.
        $this->applyMajorProgramScope($query, $user, 'student.program', $request);

        $perPage = min(max((int) $request->integer('limit', 15), 1), 100);
        $paginator = $query->orderByDesc('id')->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn(StudentDocument $d) => $this->serialize($d))->all(),
            'meta' => ['total' => $paginator->total(), 'page' => $paginator->currentPage(), 'limit' => $paginator->perPage()],
        ]);
    }

    public function show(Request $request, StudentDocument $document): JsonResponse
    {
        $this->requireStaffOrSelf($request, $document);

        return response()->json(['data' => $this->serialize($document)]);
    }

    public function byStudent(Request $request, int $studentId): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->student?->id === $studentId,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view these documents.'
        );

        $query = StudentDocument::query()->where('student_id', $studentId);
        if ($request->filled('documentType')) {
            $query->where('document_type', $request->string('documentType'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json(['data' => $query->get()->map(fn(StudentDocument $d) => $this->serialize($d))->values()->all()]);
    }

    public function store(UploadDocumentRequest $request): JsonResponse
    {
        $user = $this->requireAdminOrStudent($request);
        $payload = $request->validated();

        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole('admin') || $user->student?->id === $payload['studentId'],
            Response::HTTP_FORBIDDEN,
            'You may only upload documents for yourself.'
        );

        $document = $this->documents->upload($payload['studentId'], $payload['documentType'], $request->file('file'), $user);

        return response()->json($this->serialize($document), Response::HTTP_CREATED);
    }

    public function update(UpdateDocumentRequest $request, StudentDocument $document): JsonResponse
    {
        $admin = $this->requireAdmin($request);
        $payload = $request->validated();

        $document->update(array_filter([
            'document_type' => $payload['documentType'] ?? null,
        ], static fn ($v) => $v !== null));

        return response()->json(['data' => $this->serialize($document->fresh())]);
    }

    public function destroy(Request $request, StudentDocument $document): JsonResponse
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);

        $isOwner = $user->student?->id === $document->student_id;
        abort_unless(
            $user->hasAnyRole('admin') || ($isOwner && in_array($document->status, ['pending', 'rejected'], true)),
            Response::HTTP_FORBIDDEN,
            $isOwner ? 'Only pending or rejected documents can be deleted.' : 'You are not allowed to delete this document.'
        );

        $this->documents->delete($document, $user);

        return response()->json(status: Response::HTTP_NO_CONTENT);
    }

    public function verify(VerifyDocumentRequest $request, StudentDocument $document): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $updated = $this->documents->verify($document, $staff);

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'verifiedBy' => $updated->verified_by,
            'verifiedAt' => optional($updated->verified_at)?->toISOString(),
        ]);
    }

    public function reject(RejectDocumentRequest $request, StudentDocument $document): JsonResponse
    {
        $staff = $this->requireStaff($request);
        $updated = $this->documents->reject($document, $request->validated('reason'), $staff);

        return response()->json([
            'id' => $updated->id,
            'status' => $updated->status,
            'verifiedBy' => $updated->verified_by,
            'verifiedAt' => optional($updated->verified_at)?->toISOString(),
        ]);
    }

    /**
     * Rarely actually hit once Cloudinary is active — urlFor() (used by
     * every serialize() below) already hands the frontend the real
     * Cloudinary URL directly, so there's no reason to route through here
     * for those. This still exists for 'local'-disk rows (no public URL of
     * their own — this authenticated stream is the only way to fetch one)
     * and as a safety net: a Cloudinary-stored document.file_path is
     * already a full URL, so if this route IS hit for one, redirect
     * straight to it rather than trying to treat a URL as a local path.
     */
    public function download(Request $request, StudentDocument $document): StreamedResponse|RedirectResponse
    {
        $this->requireStaffOrSelf($request, $document);

        if (DocumentStorage::isUrl($document->file_path)) {
            return redirect()->away($document->file_path);
        }

        $disk = Storage::disk('local');
        abort_unless($disk->exists($document->file_path), Response::HTTP_NOT_FOUND, 'File not found.');

        return $disk->download($document->file_path, $document->file_name);
    }

    private function serialize(StudentDocument $d): array
    {
        return [
            'id' => $d->id,
            'studentId' => $d->student_id,
            'documentType' => $d->document_type,
            'fileName' => $d->file_name,
            'filePath' => $d->file_path,
            'downloadUrl' => $this->documents->urlFor($d),
            'fileSize' => $d->file_size,
            'mimeType' => $d->mime_type,
            'status' => $d->status,
            'verifiedBy' => $d->verified_by,
            'verifiedAt' => optional($d->verified_at)?->toISOString(),
            'uploadedAt' => optional($d->uploaded_at)?->toISOString(),
            'createdAt' => optional($d->created_at)?->toISOString(),
        ];
    }

    private function authenticatedUser(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED, 'Authentication is required.');

        return $user;
    }

    private function requireStaff(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'staff']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireAdmin(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole('admin'), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireAdminOrStudent(Request $request): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing('roles');
        abort_unless($user->hasAnyRole(['admin', 'student']), Response::HTTP_FORBIDDEN, 'You are not allowed to perform this action.');

        return $user;
    }

    private function requireStaffOrSelf(Request $request, StudentDocument $document): User
    {
        $user = $this->authenticatedUser($request);
        $user->loadMissing(['roles', 'student']);
        abort_unless(
            $user->hasAnyRole(['admin', 'staff']) || $user->student?->id === $document->student_id,
            Response::HTTP_FORBIDDEN,
            'You are not allowed to view this document.'
        );

        return $user;
    }
}
