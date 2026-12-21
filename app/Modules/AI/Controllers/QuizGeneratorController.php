<?php

namespace App\Modules\AI\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\AI\Jobs\GenerateQuizDraftJob;
use App\Modules\AI\Services\AiCourseAccess;
use App\Modules\Audit\Services\AuditService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Tutor quiz draft, review and export actions (2026-12-07). */
final class QuizGeneratorController extends Controller
{
    public function __construct(private readonly AiCourseAccess $access) {}

    public function store(Request $request): JsonResponse
    {
        $user = $this->tutor($request);
        $data = $request->validate([
            'courseOfferingId' => ['required', 'integer', 'exists:course_offerings,id'],
            'sourceDocumentIds' => ['required', 'array', 'min:1', 'max:20'], 'sourceDocumentIds.*' => ['required', 'integer', 'distinct'],
            'number' => ['required', 'integer', 'min:5', 'max:50'],
            'types' => ['required', 'array'], 'types.MCQ' => ['required', 'integer', 'min:0'], 'types.TRUE_FALSE' => ['required', 'integer', 'min:0'], 'types.SHORT_ANSWER' => ['required', 'integer', 'min:0'],
            'difficulty' => ['required', 'array'], 'difficulty.EASY' => ['required', 'integer', 'min:0', 'max:100'], 'difficulty.MEDIUM' => ['required', 'integer', 'min:0', 'max:100'], 'difficulty.HARD' => ['required', 'integer', 'min:0', 'max:100'],
            'bloomLevels' => ['required', 'array', 'min:1'], 'bloomLevels.*' => ['required', 'in:REMEMBER,UNDERSTAND,APPLY,ANALYSE'], 'purpose' => ['required', 'in:GRADED,PRACTICE,REVISION'],
        ]);
        abort_unless($this->access->allows($user, (int) $data['courseOfferingId']), 403, 'You are not assigned to this course.');
        abort_unless(array_sum($data['types']) === (int) $data['number'], 422, 'Question type counts must add up to the requested number.');
        abort_unless(array_sum($data['difficulty']) === 100, 422, 'Difficulty percentages must add up to 100.');
        $sourceIds = array_map('intval', $data['sourceDocumentIds']);
        $count = DB::table('ai_documents')->whereIn('id', $sourceIds)->where('course_offering_id', $data['courseOfferingId'])->where('status', 'READY')->count();
        abort_unless($count === count($sourceIds), 422, 'Choose only ready materials from this course.');
        $setId = DB::table('ai_question_sets')->insertGetId([
            'course_offering_id' => $data['courseOfferingId'], 'created_by' => $user->id,
            'source_document_ids' => json_encode($sourceIds, JSON_THROW_ON_ERROR),
            'settings' => json_encode(['number' => $data['number'], 'types' => $data['types'], 'difficulty' => $data['difficulty'], 'bloomLevels' => $data['bloomLevels'], 'purpose' => $data['purpose']], JSON_THROW_ON_ERROR),
            'status' => 'GENERATING', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $jobId = DB::table('ai_jobs')->insertGetId(['type' => 'QUIZ_GENERATION', 'subject_type' => 'AiQuestionSet', 'subject_id' => $setId, 'status' => 'QUEUED', 'created_at' => now(), 'updated_at' => now()]);
        GenerateQuizDraftJob::dispatch((int) $setId, (int) $jobId);
        return response()->json(['data' => ['questionSetId' => $setId, 'jobId' => $jobId, 'message' => 'Question draft generation has been queued. Review each question before use.']], 202);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->tutor($request);
        $data = $request->validate(['courseOfferingId' => ['required', 'integer']]);
        abort_unless($this->access->allows($user, (int) $data['courseOfferingId']), 403);
        $sets = DB::table('ai_question_sets as s')->leftJoin('ai_jobs as j', fn ($join) => $join->on('j.subject_id', '=', 's.id')->where('j.subject_type', '=', 'AiQuestionSet'))
            ->where('s.course_offering_id', $data['courseOfferingId'])->orderByDesc('s.created_at')->select('s.*', 'j.status as job_status', 'j.error as job_error')->get();
        return response()->json(['data' => $sets]);
    }

    public function show(Request $request, int $set): JsonResponse
    {
        $user = $this->tutor($request); $record = $this->ownedSet($set, $user);
        $job = DB::table('ai_jobs')->where('subject_type', 'AiQuestionSet')->where('subject_id', $set)->orderByDesc('id')->first();
        return response()->json(['data' => ['set' => $record, 'job' => $job, 'questions' => DB::table('ai_questions')->where('question_set_id', $set)->orderBy('id')->get()]]);
    }

    public function updateQuestion(Request $request, int $set, int $question, AuditService $audit): JsonResponse
    {
        $user = $this->tutor($request); $this->ownedSet($set, $user);
        $row = DB::table('ai_questions')->where('question_set_id', $set)->where('id', $question)->first(); abort_unless($row, 404);
        $data = $request->validate(['stem' => ['required', 'string', 'max:5000'], 'options' => ['required', 'array'], 'options.*' => ['string', 'max:1000'], 'answer' => ['required', 'string', 'max:5000'], 'explanation' => ['required', 'string', 'max:5000']]);
        $source = json_decode($row->source_ref, true) ?: [];
        $duplicateStems = DB::table('ai_questions')->where('question_set_id', $set)->where('id', '!=', $question)->pluck('stem')->all();
        $candidate = ['type' => $row->type, 'stem' => $data['stem'], 'options' => $data['options'], 'answer' => $data['answer'], 'explanation' => $data['explanation'], 'difficulty' => $row->difficulty, 'bloom_level' => $row->bloom_level, 'source' => $source];
        $valid = app(\App\Modules\AI\Services\QuizQuestionValidator::class)->validate([$candidate], array_map('intval', json_decode($this->ownedSet($set, $user)->source_document_ids, true) ?: []), $duplicateStems);
        abort_unless(count($valid['valid']) === 1, 422, $valid['invalid'][0]['reason'] ?? 'Question is invalid.');
        DB::table('ai_questions')->where('id', $question)->update(['stem' => $data['stem'], 'options' => json_encode($data['options'], JSON_THROW_ON_ERROR), 'answer' => $data['answer'], 'explanation' => $data['explanation'], 'edited' => true, 'status' => 'DRAFT', 'updated_at' => now()]);
        $audit->log(['userId' => $user->id, 'action' => 'UPDATE', 'entityType' => 'AiQuestion', 'entityId' => $question, 'oldValues' => ['stem' => $row->stem], 'newValues' => ['stem' => $data['stem'], 'edited' => true]]);
        return response()->json(['message' => 'Question changes saved.']);
    }

    public function decideQuestion(Request $request, int $set, int $question, AuditService $audit): JsonResponse
    {
        $user = $this->tutor($request); $this->ownedSet($set, $user);
        $data = $request->validate(['status' => ['required', 'in:APPROVED,REJECTED']]);
        $row = DB::table('ai_questions')->where('question_set_id', $set)->where('id', $question)->first(); abort_unless($row, 404);
        DB::table('ai_questions')->where('id', $question)->update(['status' => $data['status'], 'updated_at' => now()]);
        $audit->log(['userId' => $user->id, 'action' => $data['status'] === 'APPROVED' ? 'APPROVE' : 'REJECT', 'entityType' => 'AiQuestion', 'entityId' => $question, 'oldValues' => ['status' => $row->status], 'newValues' => ['status' => $data['status'], 'questionSetId' => $set]]);
        $remaining = DB::table('ai_questions')->where('question_set_id', $set)->whereNotIn('status', ['APPROVED', 'REJECTED'])->exists();
        $approved = DB::table('ai_questions')->where('question_set_id', $set)->where('status', 'APPROVED')->exists();
        if (!$remaining && $approved) DB::table('ai_question_sets')->where('id', $set)->update(['status' => 'APPROVED', 'updated_at' => now()]);
        return response()->json(['message' => $data['status'] === 'APPROVED' ? 'Question approved.' : 'Question rejected.']);
    }

    public function export(Request $request, int $set): Response
    {
        $user = $this->tutor($request); $this->ownedSet($set, $user);
        $data = $request->validate(['format' => ['required', 'in:MOODLE_XML,GIFT']]);
        $questions = DB::table('ai_questions')->where('question_set_id', $set)->where('status', 'APPROVED')->orderBy('id')->get();
        abort_if($questions->isEmpty(), 422, 'Approve at least one question before exporting.');
        $body = $data['format'] === 'GIFT' ? $this->gift($questions) : $this->moodleXml($questions);
        DB::table('ai_question_sets')->where('id', $set)->where('status', 'APPROVED')->update(['status' => 'EXPORTED', 'updated_at' => now()]);
        $extension = $data['format'] === 'GIFT' ? 'gift' : 'xml';
        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="question-set-'.$set.'.'.$extension.'"']);
    }

    public function publishPractice(Request $request, int $set, AuditService $audit): JsonResponse
    {
        $user = $this->tutor($request); $record = $this->ownedSet($set, $user);
        $settings = json_decode($record->settings, true) ?: [];
        abort_unless(in_array($settings['purpose'] ?? '', ['PRACTICE', 'REVISION'], true), 422, 'Only practice or revision sets can be published to students.');
        abort_unless(DB::table('ai_questions')->where('question_set_id', $set)->where('status', 'APPROVED')->exists(), 422, 'Approve at least one question first.');
        DB::table('ai_question_sets')->where('id', $set)->update(['status' => 'PRACTICE_PUBLISHED', 'updated_at' => now()]);
        $audit->log(['userId' => $user->id, 'action' => 'PUBLISH', 'entityType' => 'AiPracticeSet', 'entityId' => $set]);
        return response()->json(['message' => 'Practice set published to enrolled students.']);
    }

    public function practiceSets(Request $request, AiCourseAccess $access): JsonResponse
    {
        return $this->studentPractice($request, $access);
    }

    public function studentPractice(Request $request, AiCourseAccess $access): JsonResponse
    {
        $user = $request->user(); abort_unless($user instanceof User && $user->hasAnyRole('student'), 403);
        $data = $request->validate(['courseOfferingId' => ['required', 'integer']]);
        abort_unless($access->allows($user, (int) $data['courseOfferingId']), 403);
        $sets = DB::table('ai_question_sets')->where('course_offering_id', $data['courseOfferingId'])->where('status', 'PRACTICE_PUBLISHED')->orderByDesc('updated_at')->get();
        return response()->json(['data' => $sets->map(fn ($set) => ['id' => $set->id, 'settings' => json_decode($set->settings, true), 'questions' => DB::table('ai_questions')->where('question_set_id', $set->id)->where('status', 'APPROVED')->get()->map(fn ($q) => ['id' => $q->id, 'type' => $q->type, 'stem' => $q->stem, 'options' => json_decode($q->options ?: '[]', true)])])]);
    }

    public function submitPractice(Request $request, int $set, AiCourseAccess $access): JsonResponse
    {
        $user = $request->user(); abort_unless($user instanceof User && $user->hasAnyRole('student'), 403);
        $record = DB::table('ai_question_sets')->where('id', $set)->where('status', 'PRACTICE_PUBLISHED')->first(); abort_unless($record, 404);
        abort_unless($access->allows($user, (int) $record->course_offering_id), 403);
        $data = $request->validate(['answers' => ['required', 'array'], 'answers.*' => ['nullable', 'string', 'max:5000']]);
        $questions = DB::table('ai_questions')->where('question_set_id', $set)->where('status', 'APPROVED')->orderBy('id')->get();
        $allowedIds = $questions->pluck('id')->map(fn ($id) => (string) $id)->all();
        abort_if(array_diff(array_map('strval', array_keys($data['answers'])), $allowedIds) !== [], 422, 'Answers include a question outside this practice test.');
        $score = 0; $results = [];
        foreach ($questions as $question) {
            $given = trim((string) ($data['answers'][$question->id] ?? ''));
            $correct = in_array($question->type, ['MCQ', 'TRUE_FALSE'], true)
                && mb_strtolower(preg_replace('/\\s+/', ' ', $given) ?? $given) === mb_strtolower(preg_replace('/\\s+/', ' ', trim($question->answer)) ?? trim($question->answer));
            if ($correct) $score++;
            $results[] = ['questionId' => $question->id, 'correct' => $correct, 'answer' => $question->type === 'SHORT_ANSWER' ? null : $question->answer, 'explanation' => $question->explanation];
        }
        DB::table('ai_practice_attempts')->insert(['question_set_id' => $set, 'user_id' => $user->id, 'score' => $score, 'total' => $questions->count(), 'answers' => json_encode($data['answers'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => ['score' => $score, 'total' => $questions->count(), 'results' => $results]]);
    }

    private function ownedSet(int $set, User $user): object
    {
        $record = DB::table('ai_question_sets')->where('id', $set)->first(); abort_unless($record, 404);
        abort_unless($this->access->allows($user, (int) $record->course_offering_id), 403);
        return $record;
    }

    private function tutor(Request $request): User
    {
        $user = $request->user(); abort_unless($user instanceof User, 401);
        abort_unless($user->hasAnyRole(['tutor']), 403, 'Only assigned tutors can manage quiz drafts.');
        return $user;
    }

    private function gift($questions): string
    {
        $lines = [];
        foreach ($questions as $q) {
            $options = json_decode($q->options ?: '[]', true) ?: [];
            $stem = $this->giftEscape($q->stem);
            if ($q->type === 'MCQ') {
                $answers = [];
                foreach ($options as $option) $answers[] = (trim($option) === trim($q->answer) ? '=' : '~').$this->giftEscape($option);
                $body = '{'.implode(' ', $answers).'}';
            } elseif ($q->type === 'TRUE_FALSE') $body = '{'.(strtolower($q->answer) === 'true' ? 'T' : 'F').'}';
            else $body = '{='.$this->giftEscape($q->answer).'}';
            $lines[] = '::'.$this->giftEscape(mb_substr($q->stem, 0, 80))."::\n{$stem} {$body}";
        }
        return implode("\n\n", $lines)."\n";
    }

    private function giftEscape(string $value): string { return str_replace(['\\', '~', '=', '#', '{', '}', ':'], ['\\\\', '\\~', '\\=', '\\#', '\\{', '\\}', '\\:'], $value); }

    private function moodleXml($questions): string
    {
        $xml = new \DOMDocument('1.0', 'UTF-8'); $xml->formatOutput = true; $quiz = $xml->appendChild($xml->createElement('quiz'));
        foreach ($questions as $index => $q) {
            $type = match ($q->type) { 'MCQ' => 'multichoice', 'TRUE_FALSE' => 'truefalse', default => 'shortanswer' };
            $question = $quiz->appendChild($xml->createElement('question')); $question->setAttribute('type', $type);
            $name = $question->appendChild($xml->createElement('name')); $name->appendChild($xml->createElement('text'))->appendChild($xml->createTextNode('Question '.($index + 1)));
            $questionText = $question->appendChild($xml->createElement('questiontext')); $questionText->setAttribute('format', 'html');
            $text = $questionText->appendChild($xml->createElement('text')); $text->appendChild($xml->createCDATASection('<p>'.htmlspecialchars($q->stem, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</p>'));
            if ($q->type === 'MCQ') {
                $question->appendChild($xml->createElement('single'))->appendChild($xml->createTextNode('true'));
                $question->appendChild($xml->createElement('shuffleanswers'))->appendChild($xml->createTextNode('true'));
                foreach ((json_decode($q->options ?: '[]', true) ?: []) as $option) {
                    $answer = $question->appendChild($xml->createElement('answer')); $answer->setAttribute('fraction', trim($option) === trim($q->answer) ? '100' : '0');
                    $answer->appendChild($xml->createElement('text'))->appendChild($xml->createTextNode($option));
                    $answer->appendChild($xml->createElement('feedback'))->appendChild($xml->createElement('text'))->appendChild($xml->createTextNode($q->explanation));
                }
            } elseif ($q->type === 'TRUE_FALSE') {
                foreach (['true', 'false'] as $choice) { $answer = $question->appendChild($xml->createElement('answer')); $answer->setAttribute('fraction', strtolower($q->answer) === $choice ? '100' : '0'); $answer->appendChild($xml->createElement('text'))->appendChild($xml->createTextNode($choice)); }
            } else {
                $answer = $question->appendChild($xml->createElement('answer')); $answer->setAttribute('fraction', '100'); $answer->appendChild($xml->createElement('text'))->appendChild($xml->createTextNode($q->answer));
            }
        }
        return $xml->saveXML() ?: '';
    }
}
