<?php

namespace App\Modules\AI\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\AI\Jobs\TranscribeLectureJob;
use App\Modules\AI\Services\AiCourseAccess;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Moodle recording intake, tutor review and published student transcript views (2026-12-08). */
final class LectureController extends Controller
{
    public function index(Request $request, int $courseOfferingId, AiCourseAccess $access): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($access->allows($user, $courseOfferingId), 403);
        $rows = DB::table('ai_recordings as r')->leftJoin('ai_lecture_notes as n', 'n.recording_id', '=', 'r.id')->where('r.course_offering_id', $courseOfferingId)
            ->when(!$user->hasAnyRole(['tutor']), fn ($q) => $q->where('r.status', 'PUBLISHED')->where('n.status', 'PUBLISHED'))
            ->orderByDesc('r.created_at')->get(['r.id', 'r.title', 'r.duration_s', 'r.status', 'n.status as notes_status', 'n.published_at']);
        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, AiCourseAccess $access): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($user->hasAnyRole('tutor'), 403, 'Only the assigned tutor can add a lecture recording.');
        $data = $request->validate(['courseOfferingId' => ['required', 'integer', 'exists:course_offerings,id'], 'moduleId' => ['required', 'integer'], 'title' => ['required', 'string', 'max:255']]);
        abort_unless($access->allows($user, (int) $data['courseOfferingId']), 403);
        abort_unless(config('ai.stt.enabled') && config('ai.stt.driver') === 'whisper_local', 503, 'Local speech-to-text is not configured. Ask an administrator to configure the transcription worker.');
        $id = DB::table('ai_recordings')->insertGetId(['course_offering_id' => $data['courseOfferingId'], 'source' => 'MOODLE', 'source_ref' => (string) $data['moduleId'], 'created_by' => $user->id, 'title' => $data['title'], 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]);
        $jobId = DB::table('ai_jobs')->insertGetId(['type' => 'TRANSCRIPTION', 'subject_type' => 'AiRecording', 'subject_id' => $id, 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]);
        TranscribeLectureJob::dispatch((int) $id, (int) $jobId);
        return response()->json(['data' => ['recordingId' => $id, 'jobId' => $jobId, 'message' => 'Transcription queued. The tutor must review notes before students can see them.']], 202);
    }

    public function show(Request $request, int $recordingId, AiCourseAccess $access): JsonResponse
    {
        $user = $this->user($request);
        $record = DB::table('ai_recordings')->where('id', $recordingId)->first(); abort_unless($record, 404);
        abort_unless($access->allows($user, (int) $record->course_offering_id), 403);
        $notes = DB::table('ai_lecture_notes')->where('recording_id', $recordingId)->first();
        $isTutor = $user->hasAnyRole('tutor');
        abort_unless($isTutor || ($notes && $notes->status === 'PUBLISHED'), 404);
        $transcript = DB::table('ai_transcripts')->where('recording_id', $recordingId)->first();
        return response()->json(['data' => ['recording' => $record, 'notes' => $notes, 'transcript' => $transcript]]);
    }

    public function updateReview(Request $request, int $recordingId, AiCourseAccess $access, AuditService $audit): JsonResponse
    {
        $user = $this->user($request);
        abort_unless($user->hasAnyRole('tutor'), 403);
        $record = DB::table('ai_recordings')->where('id', $recordingId)->first(); abort_unless($record, 404);
        abort_unless($access->allows($user, (int) $record->course_offering_id), 403);
        $data = $request->validate(['summary' => ['required', 'string', 'max:20000'], 'key_points' => ['present', 'array', 'max:100'], 'key_points.*.point' => ['required', 'string', 'max:1000'], 'key_points.*.timestamp_s' => ['required', 'integer', 'min:0'], 'definitions' => ['present', 'array', 'max:100'], 'definitions.*.term' => ['required', 'string', 'max:255'], 'definitions.*.definition' => ['required', 'string', 'max:2000'], 'definitions.*.timestamp_s' => ['required', 'integer', 'min:0'], 'revision_notes' => ['required', 'string', 'max:50000'], 'faq' => ['present', 'array', 'max:100'], 'faq.*.question' => ['required', 'string', 'max:1000'], 'faq.*.answer' => ['required', 'string', 'max:2000']]);
        $note = DB::table('ai_lecture_notes')->where('recording_id', $recordingId)->first(); abort_unless($note, 409, 'Notes are not ready for review yet.');
        DB::table('ai_lecture_notes')->where('id', $note->id)->update(['summary' => $data['summary'], 'key_points' => json_encode($data['key_points'], JSON_THROW_ON_ERROR), 'definitions' => json_encode($data['definitions'], JSON_THROW_ON_ERROR), 'revision_notes' => $data['revision_notes'], 'faq' => json_encode($data['faq'], JSON_THROW_ON_ERROR), 'updated_at' => now()]);
        $audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'AiLectureNotes', 'entityId' => $note->id, 'newValues' => ['recordingId' => $recordingId]]);
        return response()->json(['message' => 'Lecture notes saved for review.']);
    }

    public function publish(Request $request, int $recordingId, AiCourseAccess $access, AuditService $audit): JsonResponse
    {
        $user = $this->user($request); abort_unless($user->hasAnyRole('tutor'), 403);
        $record = DB::table('ai_recordings')->where('id', $recordingId)->first(); abort_unless($record, 404);
        abort_unless($access->allows($user, (int) $record->course_offering_id), 403);
        $note = DB::table('ai_lecture_notes')->where('recording_id', $recordingId)->first(); abort_unless($note, 409, 'Notes are not ready for review.');
        DB::table('ai_lecture_notes')->where('id', $note->id)->update(['status' => 'PUBLISHED', 'reviewed_by' => $user->id, 'published_at' => now(), 'updated_at' => now()]);
        DB::table('ai_recordings')->where('id', $recordingId)->update(['status' => 'PUBLISHED', 'updated_at' => now()]);
        $audit->log(['userId' => $user->id, 'action' => 'PUBLISH', 'entityType' => 'AiLectureNotes', 'entityId' => $note->id]);
        return response()->json(['message' => 'Transcript and notes are now visible to enrolled students.']);
    }

    private function user(Request $request): User
    {
        $user = $request->user(); abort_unless($user instanceof User, 401);
        abort_unless($user->hasAnyRole(['student', 'tutor']), 403);
        return $user;
    }
}
