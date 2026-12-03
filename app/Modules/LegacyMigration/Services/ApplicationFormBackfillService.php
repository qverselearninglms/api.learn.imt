<?php

namespace App\Modules\LegacyMigration\Services;

use App\Models\User;
use App\Modules\Audit\Services\AuditService;
use App\Modules\LegacyMigration\Support\LegacyApplicationRow;
use App\Modules\LegacyMigration\Support\LegacyValues;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Old-portal application forms that never became applications here
 * (2026-12-02). The import made applications only for applicants (no reg
 * number); students' forms were used for a few bio-data fields only, and
 * forms of people in the old users table were never read.
 *
 * From the archived old database:
 *  - the form's owner: its user_id is an application_payments or a users id
 *    (the old portal never said which); only a row that existed when the form
 *    was filled or last updated counts (ids were reused after deletions);
 *  - one form per person: the newest;
 *  - the account here: the import's link, else the same email; deleted
 *    (merged) accounts are skipped;
 *  - an application is made only for an account with none; for a student it
 *    is approved, with the admission linked to the student record.
 *
 * Preview runs everything in a transaction that is rolled back.
 */
class ApplicationFormBackfillService
{
    public function __construct(private readonly AuditService $audit) {}

    /** @return array<string, mixed> */
    public function run(bool $apply, User $actor): array
    {
        $forms = $this->archived('application_forms');
        abort_if($forms === [], Response::HTTP_UNPROCESSABLE_ENTITY, 'No application forms in the old-database archive. Run Legacy Migration step 2 (full copy of the old database) first.');
        $people = ['users' => $this->archived('users'), 'application_payments' => $this->archived('application_payments')];

        $rows = [];
        $byOwner = [];
        foreach ($forms as $id => $f) {
            if (! empty($f->deleted_at)) {
                $rows[] = $this->row($f, null, 'SKIPPED', 'The form was deleted in the old portal.');

                continue;
            }
            $filled = max(strtotime((string) ($f->created_at ?? '')) ?: 0, strtotime((string) ($f->updated_at ?? '')) ?: 0);
            $candidates = [];
            foreach (['application_payments', 'users'] as $table) {
                $p = $people[$table][(string) $f->user_id] ?? null;
                if ($p !== null && (empty($p->created_at) || strtotime((string) $p->created_at) <= $filled + 86400)) {
                    $candidates[] = [$table, $p];
                }
            }
            if ($candidates === []) {
                $rows[] = $this->row($f, null, 'NO_OWNER', "Old person #{$f->user_id} is not in the old database (deleted), or was created after this form was filled (the id was reused).");

                continue;
            }
            if (count($candidates) > 1) {
                $rows[] = $this->row($f, null, 'AMBIGUOUS', "Old id {$f->user_id} is a different person in both old tables.");

                continue;
            }
            [$table, $p] = $candidates[0];
            $key = "$table|{$p->id}";
            $byOwner[$key][] = [$f, $table, $p];
        }

        $created = 0;
        DB::beginTransaction();
        try {
            foreach ($byOwner as $list) {
                usort($list, fn ($a, $b) => [strtotime((string) ($b[0]->updated_at ?? $b[0]->created_at)), (int) $b[0]->id] <=> [strtotime((string) ($a[0]->updated_at ?? $a[0]->created_at)), (int) $a[0]->id]);
                foreach (array_slice($list, 1) as [$f, $table, $p]) {
                    $rows[] = $this->row($f, $p, 'SUPERSEDED', "An older copy; form #{$list[0][0]->id} is this person's newest.", $table);
                }
                [$f, $table, $p] = $list[0];
                $result = $this->one($f, $table, $p, $actor);
                $created += $result['status'] === 'CREATED' ? 1 : 0;
                $rows[] = $result;
            }
            if ($apply) {
                $this->audit->log(['userId' => $actor->id, 'action' => 'BACKFILL_APPLICATION_FORMS', 'entityType' => 'AdmissionApplication', 'entityId' => 0,
                    'newValues' => ['created' => $created, 'forms' => count($forms)]]);
                DB::commit();
            } else {
                DB::rollBack();
            }
        } catch (Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        usort($rows, fn ($a, $b) => [$a['status'], $a['formId']] <=> [$b['status'], $b['formId']]);

        return ['applied' => $apply, 'forms' => count($forms), 'counts' => array_count_values(array_column($rows, 'status')), 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function one(object $f, string $table, object $p, User $actor): array
    {
        $userId = DB::table('legacy_id_map')->where('legacy_table', $table)->where('legacy_id', (string) $p->id)->where('entity', 'user')->value('new_id');
        $email = LegacyValues::email($p->email ?? null);
        $u = $userId !== null ? DB::table('users')->where('id', $userId)->first(['id', 'email', 'deleted_at']) : null;
        if (($u === null || $u->deleted_at !== null) && $email !== null) {
            $u = DB::table('users')->whereRaw('LOWER(email) = ?', [$email])->whereNull('deleted_at')->first(['id', 'email', 'deleted_at']) ?? $u;
        }
        if ($u === null) {
            return $this->row($f, $p, 'NO_ACCOUNT', 'This person has no account here.', $table);
        }
        if ($u->deleted_at !== null) {
            return $this->row($f, $p, 'ACCOUNT_DELETED', "Their account here (#{$u->id}) was deleted (merged or removed).", $table, (int) $u->id);
        }
        $existing = DB::table('admission_applications')->where('user_id', $u->id)->orderByDesc('id')->first(['id', 'application_number', 'status']);
        if ($existing !== null) {
            return $this->row($f, $p, 'EXISTS', "Already has application {$existing->application_number} ({$existing->status}).", $table, (int) $u->id);
        }

        $student = DB::table('students')->where('user_id', $u->id)->first(['id', 'program_id', 'entry_session_id', 'current_level_id', 'entry_level_id', 'admission_id', 'admission_date', 'matric_number', 'entry_mode', 'status']);
        $choice = DB::table('admission_program_choices')->where('user_id', $u->id)->orderByDesc('id')->first(['program_id', 'session_id']);
        $programId = $student?->program_id ?? $choice?->program_id;
        $sessionId = $student?->entry_session_id ?? $choice?->session_id;
        if ($programId === null || $sessionId === null) {
            return $this->row($f, $p, 'NO_PROGRAMME', 'No programme or session to file the application under (no student record or programme choice).', $table, (int) $u->id);
        }
        $sessionName = (string) DB::table('academic_sessions')->where('id', $sessionId)->value('name');
        $status = $student !== null ? 'approved' : match (Str::upper((string) ($p->admission_status ?? ''))) {
            'ADMITTED' => 'approved', 'NOT_ADMITTED' => 'denied', 'INPROGRESS' => 'under_review', default => 'pending',
        };
        $number = 'LEG-APP-'.($table === 'users' ? 'U' : '').$p->id;
        if (DB::table('admission_applications')->where('application_number', $number)->exists()) {
            $number = substr($number.'-F'.$f->id, 0, 30);
        }
        [$row, $defaulted] = LegacyApplicationRow::build($p, $f, (int) $u->id, (int) $sessionId, $sessionName, (int) $programId, $status, $number,
            $table === 'users' ? 'legacyUsersId' : 'legacyApplicationPaymentsId');
        $now = now();
        $appId = DB::table('admission_applications')->insertGetId($row + ['created_at' => $f->created_at ?? $now, 'updated_at' => $now]);
        $school = LegacyValues::text($f->university ?? $f->college ?? null, 200);
        if ($school !== null) {
            DB::table('application_academic_records')->insert(['application_id' => $appId, 'institution' => $school,
                'qualification' => LegacyValues::text($f->degree ?? $f->o_level ?? null, 100) ?? 'Unspecified', 'year_obtained' => '', 'grade' => '']);
        }
        DB::table('legacy_id_map')->updateOrInsert(['legacy_table' => 'application_forms', 'legacy_id' => (string) $f->id, 'entity' => 'application'],
            ['new_table' => 'admission_applications', 'new_id' => $appId, 'created_at' => $now]);

        // A student's admission, linked to their student record.
        $admissionNote = '';
        if ($student !== null && $student->admission_id === null) {
            $levelId = $student->entry_level_id ?? DB::table('levels')->orderBy('numeric_value')->value('id');
            $admissionId = DB::table('admissions')->insertGetId([
                'application_id' => $appId,
                'matric_number' => DB::table('admissions')->where('matric_number', $student->matric_number)->exists() ? null : $student->matric_number,
                'admission_number' => substr('ADM-LEG-'.($table === 'users' ? 'U' : '').$p->id, 0, 30),
                'program_id' => $programId, 'level_id' => $levelId, 'session_id' => $sessionId,
                'admission_date' => $student->admission_date ?? $f->created_at ?? $now,
                'admission_type' => Str::upper((string) ($student->entry_mode ?: 'UTME')),
                'status' => 'ACCEPTED', 'created_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('students')->where('id', $student->id)->update(['admission_id' => $admissionId, 'updated_at' => $now]);
            $admissionNote = ' Admission linked to their student record.';
        }

        return $this->row($f, $p, 'CREATED', "Application $number ($status) made from the form.".$admissionNote
            .($defaulted !== [] ? ' Placeholders for: '.implode(', ', $defaulted).'.' : ''), $table, (int) $u->id, $student !== null);
    }

    /** @return array<string, mixed> */
    private function row(object $f, ?object $p, string $status, string $detail, ?string $table = null, ?int $userId = null, ?bool $isStudent = null): array
    {
        return [
            'formId' => (int) $f->id, 'oldUserId' => (int) $f->user_id, 'formDate' => substr((string) ($f->updated_at ?? $f->created_at ?? ''), 0, 10),
            'oldTable' => $table, 'name' => $p ? trim(($p->first_name ?? '').' '.($p->other_name ?? '').' '.($p->last_name ?? '')) : null,
            'email' => $p->email ?? null, 'regNumber' => $p->reg_number ?? null,
            'portalUserId' => $userId, 'portalEmail' => $userId ? DB::table('users')->where('id', $userId)->value('email') : null, 'isStudent' => $isStudent,
            'status' => $status, 'detail' => $detail,
        ];
    }

    /** @return array<string, object> archived old rows of a table, by old id */
    private function archived(string $table): array
    {
        $out = [];
        foreach (DB::table('legacy_archive_rows')->where('legacy_table', $table)->get(['legacy_id', 'data']) as $r) {
            $d = json_decode((string) $r->data);
            if (is_object($d)) {
                $out[(string) $r->legacy_id] = $d;
            }
        }

        return $out;
    }
}
