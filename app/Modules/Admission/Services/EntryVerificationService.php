<?php

namespace App\Modules\Admission\Services;

use App\Models\Academic\Level;
use App\Models\Admission\AdmissionProgramChoice;
use App\Models\Admission\AdmissionStageProgress;
use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Notification\Services\NotificationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Direct-entry and transfer verification (2026-11-28). An admin checks the
 * applicant's qualification (A-level, ND, NCE...) before they may pay the
 * acceptance fee (AdmissionStageProgressService::initiatePayment()):
 *
 *  - approve: direct entry at the programme's direct entry level (or another
 *    level the admin picks); a transfer at the level the admin picks;
 *  - change to UTME: no longer needs checking, starts at the entry level;
 *  - reject: the applicant can't pay until they change their choice.
 *
 * Changing the programme or entry mode afterwards clears the decision
 * (AdmissionProgramChoice::booted()).
 */
class EntryVerificationService
{
    public const STATUSES = ['PENDING', 'APPROVED', 'REJECTED'];

    public function __construct(
        private readonly EntryLevelResolver $levels,
        private readonly AuditService $audit,
    ) {}

    /**
     * @param  list<int>|null  $majorProgramIds  null = every major programme
     * @return list<array<string, mixed>>
     */
    public function list(string $status, ?string $search, ?array $majorProgramIds): array
    {
        $q = AdmissionProgramChoice::query()
            ->whereIn('entry_mode', EntryLevelResolver::NEEDS_VERIFICATION)
            ->whereNotNull('program_id')
            ->with(['user', 'program.directEntryLevel', 'program.entryLevel', 'session'])
            ->whereDoesntHave('user.student');
        $status === 'PENDING' ? $q->whereNull('entry_verification_status') : $q->where('entry_verification_status', $status);
        if ($majorProgramIds !== null) {
            $q->whereHas('program', fn ($p) => $p->whereIn('major_program_id', $majorProgramIds ?: [0]));
        }
        if ($search !== null && trim($search) !== '') {
            $term = '%'.trim($search).'%';
            $q->whereHas('user', fn ($u) => $u->where('email', 'like', $term)->orWhere('first_name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('phone_number', 'like', $term));
        }

        return $q->orderBy('updated_at')->limit(500)->get()->map(fn (AdmissionProgramChoice $c) => $this->row($c))->all();
    }

    public function approve(AdmissionProgramChoice $choice, ?int $levelId, ?string $note, User $actor): array
    {
        $this->assertOpen($choice);
        if ($choice->entry_mode === 'TRANSFER') {
            abort_if($levelId === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'Pick the level this transfer student starts at.');
        }
        $levelId ??= $this->levels->directEntryLevelId($choice->program);
        abort_if($levelId === null, Response::HTTP_UNPROCESSABLE_ENTITY, 'This programme has no direct entry level; set it on the programme or pick a level.');

        $this->decide($choice, ['entry_verification_status' => 'APPROVED', 'entry_level_id' => $levelId, 'entry_verification_note' => $note], $actor, 'ENTRY_VERIFICATION_APPROVED');
        $level = Level::query()->whereKey($levelId)->value('name');
        $this->notify($choice, $actor, 'Your entry qualification was approved',
            "Your {$this->modeLabel($choice->entry_mode)} application was approved. You will start at {$level}. You can now pay your acceptance fee.");

        return $this->row($choice->fresh(['user', 'program.directEntryLevel', 'program.entryLevel', 'session']));
    }

    public function changeToUtme(AdmissionProgramChoice $choice, ?string $note, User $actor): array
    {
        $this->assertOpen($choice);
        $from = $choice->entry_mode;
        // Saved without the reset in booted(), then the decision recorded.
        DB::transaction(function () use ($choice, $note, $actor, $from) {
            $choice->forceFill(['entry_mode' => 'UTME', 'entry_verification_status' => null, 'entry_level_id' => null,
                'entry_verification_note' => $note, 'entry_verified_by' => $actor->id, 'entry_verified_at' => now()])->saveQuietly();
            $this->audit->log(['userId' => $actor->id, 'action' => 'ENTRY_VERIFICATION_CHANGED_TO_UTME', 'entityType' => 'AdmissionProgramChoice', 'entityId' => $choice->id,
                'oldValues' => ['entryMode' => $from], 'newValues' => ['entryMode' => 'UTME', 'note' => $note]]);
        });
        $this->notify($choice, $actor, 'Your entry mode was changed to UTME',
            'Your '.$this->modeLabel($from).' qualification could not be accepted, so your application continues as UTME (100 level).'.($note ? " Note: $note" : '').' You can now pay your acceptance fee.');

        return $this->row($choice->fresh(['user', 'program.directEntryLevel', 'program.entryLevel', 'session']));
    }

    public function reject(AdmissionProgramChoice $choice, string $note, User $actor): array
    {
        $this->assertOpen($choice);
        $this->decide($choice, ['entry_verification_status' => 'REJECTED', 'entry_level_id' => null, 'entry_verification_note' => $note], $actor, 'ENTRY_VERIFICATION_REJECTED');
        $this->notify($choice, $actor, 'Your entry qualification was not accepted',
            "Your {$this->modeLabel($choice->entry_mode)} qualification was not accepted: $note. Change your programme choice or entry mode to continue.");

        return $this->row($choice->fresh(['user', 'program.directEntryLevel', 'program.entryLevel', 'session']));
    }

    /** For the applicant's own admission page. @return array<string, mixed>|null */
    public static function statusFor(?AdmissionProgramChoice $choice): ?array
    {
        if (! EntryLevelResolver::needsVerification($choice)) {
            return null;
        }

        return [
            'entryMode' => $choice->entry_mode,
            'status' => $choice->entry_verification_status ?? 'PENDING',
            'levelName' => $choice->entry_level_id !== null ? Level::query()->whereKey($choice->entry_level_id)->value('name') : null,
            'note' => $choice->entry_verification_note,
        ];
    }

    // ------------------------------------------------------------------

    private function assertOpen(AdmissionProgramChoice $choice): void
    {
        abort_unless(EntryLevelResolver::needsVerification($choice), Response::HTTP_CONFLICT, 'This applicant is not direct entry or transfer.');
        abort_if(DB::table('students')->where('user_id', $choice->user_id)->exists(), Response::HTTP_CONFLICT, 'This applicant is already a student.');
    }

    private function decide(AdmissionProgramChoice $choice, array $values, User $actor, string $action): void
    {
        DB::transaction(function () use ($choice, $values, $actor, $action) {
            $old = $choice->only(['entry_verification_status', 'entry_level_id']);
            $choice->forceFill($values + ['entry_verified_by' => $actor->id, 'entry_verified_at' => now()])->saveQuietly();
            $this->audit->log(['userId' => $actor->id, 'action' => $action, 'entityType' => 'AdmissionProgramChoice', 'entityId' => $choice->id,
                'oldValues' => $old, 'newValues' => $values]);
        });
    }

    private function notify(AdmissionProgramChoice $choice, User $actor, string $subject, string $body): void
    {
        try {
            app(NotificationService::class)->send(['userId' => $choice->user_id, 'channel' => 'IN_APP', 'subject' => $subject, 'body' => $body], $actor);
        } catch (Throwable $e) {
            Log::warning('Entry verification notice failed', ['choiceId' => $choice->id, 'error' => $e->getMessage()]);
        }
    }

    private function modeLabel(string $mode): string
    {
        return $mode === 'TRANSFER' ? 'transfer' : 'direct entry';
    }

    /** @return array<string, mixed> */
    private function row(AdmissionProgramChoice $c): array
    {
        $program = $c->program;

        return [
            'choiceId' => $c->id,
            'userId' => $c->user_id,
            'name' => trim(($c->user?->first_name ?? '').' '.($c->user?->last_name ?? '')),
            'email' => $c->user?->email,
            'phone' => $c->user?->phone_number,
            'entryMode' => $c->entry_mode,
            'status' => $c->entry_verification_status ?? 'PENDING',
            'program' => $program !== null ? ['id' => $program->id, 'name' => $program->name, 'majorProgramId' => $program->major_program_id] : null,
            'session' => $c->session !== null ? ['id' => $c->session->id, 'name' => $c->session->name] : null,
            'directEntryLevel' => $program?->directEntryLevel !== null ? ['id' => $program->directEntryLevel->id, 'name' => $program->directEntryLevel->name] : null,
            'entryLevel' => $c->entry_level_id !== null ? ['id' => (int) $c->entry_level_id, 'name' => Level::query()->whereKey($c->entry_level_id)->value('name')] : null,
            'note' => $c->entry_verification_note,
            'verifiedAt' => optional($c->entry_verified_at)?->toISOString(),
            'documents' => $this->documents($c),
            'updatedAt' => optional($c->updated_at)?->toISOString(),
        ];
    }

    /** Files the applicant uploaded in the admission steps (their qualification among them). */
    private function documents(AdmissionProgramChoice $c): array
    {
        $out = [];
        foreach (AdmissionStageProgress::query()->where('user_id', $c->user_id)->get(['data']) as $p) {
            foreach ((array) ($p->data['documents'] ?? []) as $d) {
                if (! empty($d['documentId'])) {
                    $out[] = ['key' => $d['key'] ?? null, 'documentId' => (int) $d['documentId'], 'fileName' => $d['fileName'] ?? null];
                }
            }
        }

        return $out;
    }
}
