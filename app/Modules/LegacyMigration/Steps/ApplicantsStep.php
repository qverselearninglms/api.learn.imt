<?php

namespace App\Modules\LegacyMigration\Steps;

use App\Modules\LegacyMigration\Support\LegacyValues;
use App\Modules\LegacyMigration\Support\Lookups;
use App\Modules\LegacyMigration\Support\People;
use App\Modules\LegacyMigration\Support\RunContext;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Step 6 - people still in the admission process (application_payments
 * rows with no reg number): account + applicant role + programme choice,
 * their application form, and an admission offer if they were admitted.
 * Their fees are credited by the payments step, so the stepper resumes
 * where they stopped. Required fields the old form never captured get a
 * neutral default and a warning.
 */
class ApplicantsStep extends Step
{
    public function key(): string
    {
        return 'applicants';
    }

    public function title(): string
    {
        return 'Applicants in progress';
    }

    public function description(): string
    {
        return 'Creates accounts for applicants who are not students yet, with their programme choice, application form and (if admitted) admission offer, so they continue from where they stopped. Fees they paid are credited in the payments step.';
    }

    public function legacyTables(): array
    {
        return ['application_payments'];
    }

    public function legacyCount(ConnectionInterface $legacy): ?int
    {
        try {
            return $legacy->table('application_payments')->whereNull('deleted_at')
                ->where(fn ($q) => $q->whereNull('reg_number')->orWhere('reg_number', ''))->count();
        } catch (Throwable) {
            return null;
        }
    }

    public function entities(): array
    {
        return ['applicant'];
    }

    public function run(RunContext $ctx, Lookups $lookups): void
    {
        $people = new People($ctx, $lookups);
        $current = $ctx->currentSession();

        $this->eachLegacy($ctx, 'application_payments', fn ($a) => $ctx->atomic('applicant', 'application_payments', $a->id, function () use ($ctx, $lookups, $people, $a, $current) {
            if ($ctx->mapGet('application_payments', $a->id, 'applicant') !== null) {
                if ($ctx->refreshes($a->email ?? null)) {
                    $this->refresh($ctx, $lookups, $people, $a);

                    return;
                }
                $ctx->skip('applicant', 'Already migrated in an earlier run.');

                return;
            }

            // Someone who is staff here now: left out before the programme
            // lookup, so a record with no department is not an error.
            if ($people->leftOutAsStaff('application_payments', $a, 'applicant')) {
                return;
            }

            $sessionName = LegacyValues::session($a->current_academic_session ?? null) ?? LegacyValues::session($a->academic_session ?? null) ?? $current;
            $sessionId = $lookups->sessionId($sessionName);
            $type = LegacyValues::programType($a->program);
            $programId = $lookups->programId($a->department_id, $type);
            if ($sessionId === null || $programId === null) {
                throw new \RuntimeException("Session \"$sessionName\" or programme ($type, department #{$a->department_id}) was not migrated. Run the structure step.");
            }

            $userId = $people->createUser('application_payments', $a, ['applicant'], null, 'applicant');
            if ($userId === null) {
                return;
            }
            $majorProgramId = $lookups->majorProgramId();

            // Programme choice (one per user and session) - what the stepper reads.
            if ($userId < 0 || ! DB::table('admission_program_choices')->where('user_id', $userId)->where('session_id', $sessionId)->exists()) {
                $ctx->insert('admission_program_choices', [
                    'user_id' => $userId,
                    'session_id' => $sessionId,
                    'major_program_id' => $majorProgramId,
                    'program_id' => $programId,
                    'entry_mode' => 'UTME',
                    'study_mode' => 'online',
                ]);
            }

            $form = $people->form($a->id);
            $applicationId = null;
            if ($form !== null) {
                $applicationId = $this->application($ctx, $a, $form, $userId, $sessionId, $sessionName, $programId);
            } elseif (Str::upper((string) $a->admission_status) === 'ADMITTED') {
                $ctx->warning('ADMITTED_WITHOUT_FORM', 'applicant', 'application_payments', $a->id, 'Marked ADMITTED in the old portal but has no application form, so no admission offer could be created. Create the offer manually in Admissions.');
            }

            if ($applicationId !== null && Str::upper((string) $a->admission_status) === 'ADMITTED') {
                $this->admission($ctx, $lookups, $a, $applicationId, $programId, $sessionId);
            }

            $ctx->mapPut('application_payments', $a->id, 'user', 'users', $userId);
            $ctx->mapPut('application_payments', $a->id, 'applicant', 'users', $userId);
            $ctx->count('applicant', 'created');
        }), fn ($q) => $q->whereNull('deleted_at')->where(fn ($w) => $w->whereNull('reg_number')->orWhere('reg_number', '')), 'Applicants');
    }

    /** The admission offer of someone ADMITTED in the old portal. */
    private function admission(RunContext $ctx, Lookups $lookups, object $a, int $applicationId, int $programId, int $sessionId): void
    {
        $admissionId = $ctx->insert('admissions', [
            'application_id' => $applicationId,
            'matric_number' => null,
            'admission_number' => 'ADM-LEG-' . $a->id,
            'program_id' => $programId,
            'level_id' => $lookups->levelId(LegacyValues::level($a->level) ?? 100),
            'session_id' => $sessionId,
            'admission_date' => LegacyValues::date($a->updated_at ?? null) ?? now(),
            'admission_type' => 'UTME',
            'status' => self::accepted($a) ? 'ACCEPTED' : 'OFFERED',
            'created_by' => $lookups->actorId(),
        ]);
        $ctx->mapPut('application_payments', $a->id, 'admission', 'admissions', $admissionId);
    }

    private static function accepted(object $a): bool
    {
        return Str::upper((string) $a->acceptance_fee_payment_status) === 'FULLY_PAID';
    }

    private static function applicationStatus(object $a): string
    {
        return match (Str::upper((string) $a->admission_status)) {
            'ADMITTED' => 'approved',
            'NOT_ADMITTED' => 'denied',
            'INPROGRESS' => 'under_review',
            default => 'pending',
        };
    }

    /**
     * VALID action (2026-11-13): an already-migrated applicant brought up to
     * date from the old portal: application status, the admission offer if
     * they were admitted since, and the offer accepted once the acceptance
     * fee is paid. (Someone given a reg number since is made a student by
     * the Students step of the same run.)
     */
    private function refresh(RunContext $ctx, Lookups $lookups, People $people, object $a): void
    {
        $form = $people->form($a->id);
        $applicationId = $form !== null ? $ctx->mapGet('application_forms', $form->id, 'application') : null;
        $app = $applicationId !== null ? DB::table('admission_applications')->where('id', $applicationId)->first(['id', 'status', 'program_id', 'session_id']) : null;
        if ($app === null) {
            $ctx->skip('applicant', 'Already migrated; no application form to update (the old portal has none).');

            return;
        }

        $changed = [];
        $status = self::applicationStatus($a);
        if ($app->status !== $status) {
            $ctx->update('admission_applications', (int) $app->id, ['status' => $status]);
            $changed[] = "application $app->status -> $status";
        }
        if ($status === 'approved') {
            $admissionId = $ctx->mapGet('application_payments', $a->id, 'admission');
            if ($admissionId === null) {
                $this->admission($ctx, $lookups, $a, (int) $app->id, (int) $app->program_id, (int) $app->session_id);
                $changed[] = 'admission offer created';
            } elseif (self::accepted($a) && DB::table('admissions')->where('id', $admissionId)->value('status') === 'OFFERED') {
                $ctx->update('admissions', $admissionId, ['status' => 'ACCEPTED']);
                $changed[] = 'offer accepted';
            }
        }

        if ($changed === []) {
            $ctx->skip('applicant', 'Already migrated; status already matches the old portal.');

            return;
        }
        $ctx->info('STATUS_UPDATED', 'applicant', 'application_payments', $a->id, 'Updated from the old portal: ' . implode(', ', $changed) . '.');
        $ctx->count('applicant', 'updated');
    }

    private function application(RunContext $ctx, object $a, object $form, int $userId, int $sessionId, string $sessionName, int $programId): int
    {
        // The mapping is shared with the application-form backfill (2026-12-02).
        [$row, $defaulted] = \App\Modules\LegacyMigration\Support\LegacyApplicationRow::build(
            $a, $form, $userId, $sessionId, $sessionName, $programId, self::applicationStatus($a), 'LEG-APP-' . $a->id, 'legacyApplicationPaymentsId');

        if ($defaulted !== []) {
            $ctx->warning('APPLICATION_FIELDS_DEFAULTED', 'applicant', 'application_forms', $form->id, 'The old form had no value for: ' . implode(', ', $defaulted) . '. A neutral placeholder was used; the applicant or an admin should correct it.', ['fields' => implode(',', $defaulted)]);
        }

        $id = $ctx->insert('admission_applications', $row);
        $previousSchool = LegacyValues::text($form->university ?? $form->college ?? null, 200);
        if ($previousSchool !== null) {
            $ctx->insert('application_academic_records', [
                'application_id' => $id,
                'institution' => $previousSchool,
                'qualification' => LegacyValues::text($form->degree ?? $form->o_level ?? null, 100) ?? 'Unspecified',
                'year_obtained' => '',
                'grade' => '',
            ]);
        }
        $ctx->mapPut('application_forms', $form->id, 'application', 'admission_applications', $id);

        return $id;
    }
}
