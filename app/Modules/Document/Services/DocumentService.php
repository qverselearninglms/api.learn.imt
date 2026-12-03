<?php

namespace App\Modules\Document\Services;

use App\Models\Document\StudentDocument;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * document_workflow.md. Upload, verify/reject, and deletion rules for
 * student documents.
 *
 * HOW TO GET A DOCUMENT'S URL: don't read file_path directly — it's an
 * internal storage key on the 'local' disk. Call urlFor($document), or
 * read the 'downloadUrl' field DocumentController already puts on every
 * serialized response. See DocumentStorage's class doc for the full
 * explanation of what that URL actually is on each storage backend.
 */
class DocumentService
{
    public function __construct(private readonly AuditService $audit, private readonly NotificationService $notification)
    {
    }

    public function upload(int $studentId, string $documentType, UploadedFile $file, User $actor): StudentDocument
    {
        $filename = Str::uuid() . '_' . $file->getClientOriginalName();
        $path = DocumentStorage::store($file, "documents/{$studentId}", $filename);

        $document = StudentDocument::query()->create([
            'student_id' => $studentId,
            'document_type' => $documentType,
            'file_name' => $file->getClientOriginalName(),
            'file_path' => $path,
            'file_size' => $file->getSize(),
            'mime_type' => $file->getClientMimeType(),
            'status' => 'pending',
            'uploaded_at' => now(),
        ]);

        $this->audit->log(['userId' => $actor->id, 'action' => 'CREATE', 'entityType' => 'StudentDocument', 'entityId' => $document->id, 'newValues' => ['studentId' => $studentId, 'documentType' => $documentType]]);
        Log::info('Document uploaded', ['documentId' => $document->id, 'studentId' => $studentId, 'documentType' => $documentType]);

        return $document;
    }

    public function verify(StudentDocument $document, User $actor): StudentDocument
    {
        abort_unless($document->status === 'pending', Response::HTTP_BAD_REQUEST, 'This document has already been reviewed.');
        $old = $document->only(['status', 'verified_by', 'verified_at']);

        $document->update(['status' => 'verified', 'verified_by' => $actor->id, 'verified_at' => now()]);

        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'StudentDocument', 'entityId' => $document->id, 'oldValues' => $old, 'newValues' => ['status' => 'verified']]);
        Log::info('Document verified', ['documentId' => $document->id, 'verifiedBy' => $actor->id]);

        try {
            $studentUserId = Student::query()->where('id', $document->student_id)->value('user_id');

            if ($studentUserId !== null) {
                $this->notification->send([
                    'userId' => $studentUserId,
                    'channel' => 'IN_APP',
                    'subject' => 'Document verified',
                    'body' => "Your {$document->document_type} document has been verified.",
                ], $actor);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to notify student of document verification', ['documentId' => $document->id, 'error' => $e->getMessage()]);
        }

        return $document->fresh();
    }

    public function reject(StudentDocument $document, string $reason, User $actor): StudentDocument
    {
        abort_unless($document->status === 'pending', Response::HTTP_BAD_REQUEST, 'This document has already been reviewed.');
        $old = $document->only(['status', 'verified_by', 'verified_at']);

        $document->update(['status' => 'rejected', 'verified_by' => $actor->id, 'verified_at' => now()]);

        $this->audit->log(['userId' => $actor->id, 'action' => 'UPDATE', 'entityType' => 'StudentDocument', 'entityId' => $document->id, 'oldValues' => $old, 'newValues' => ['status' => 'rejected', 'reason' => $reason]]);
        Log::info('Document rejected', ['documentId' => $document->id, 'rejectedBy' => $actor->id, 'reason' => $reason]);

        try {
            $studentUserId = Student::query()->where('id', $document->student_id)->value('user_id');

            if ($studentUserId !== null) {
                $this->notification->send([
                    'userId' => $studentUserId,
                    'channel' => 'IN_APP',
                    'subject' => 'Document rejected',
                    'body' => "Your {$document->document_type} document was rejected. Reason: {$reason}",
                ], $actor);
            }
        } catch (Throwable $e) {
            Log::warning('Failed to notify student of document rejection', ['documentId' => $document->id, 'error' => $e->getMessage()]);
        }

        return $document->fresh();
    }

    public function delete(StudentDocument $document, User $actor): void
    {
        DocumentStorage::delete($document->file_path);
        $documentId = $document->id;
        $studentId = $document->student_id;
        $old = $document->only(['student_id', 'document_type', 'file_name', 'status']);
        $document->delete();

        $this->audit->log(['userId' => $actor->id, 'action' => 'DELETE', 'entityType' => 'StudentDocument', 'entityId' => $documentId, 'oldValues' => $old]);
        Log::info('Document deleted', ['documentId' => $documentId, 'studentId' => $studentId]);
    }

    /**
     * THE URL TO GIVE THE FRONTEND for this document. On 'cloudinary' this
     * is the real, permanent, public Cloudinary URL — no auth header
     * needed, works directly in <img src> / <a href>. On 'local' (no
     * Cloudinary/AWS credentials configured) it's this app's own
     * authenticated download route instead, since local disk has no
     * public URL of its own.
     */
    public function urlFor(StudentDocument $document): string
    {
        return DocumentStorage::urlFor($document->file_path, route('documents.download', ['document' => $document->id]));
    }
}
