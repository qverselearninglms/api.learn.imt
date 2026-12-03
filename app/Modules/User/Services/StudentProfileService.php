<?php

namespace App\Modules\User\Services;

use App\Models\User\Student;
use App\Modules\Audit\Services\AuditService;
use App\Modules\Document\Services\DocumentService;
use App\Modules\Document\Services\DocumentStorage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * The details every student must have on record (2026-11-26): passport
 * photo, date of birth, gender, state of origin, phone and next of kin.
 * Students converted from the old portal can arrive without some of them;
 * until they are filled in, the portal shows only "Complete your profile".
 * The student fills them in, or an admin does it for them.
 */
class StudentProfileService
{
    /** field => label */
    public const REQUIRED = [
        'passportPhoto' => 'Passport photo',
        'dateOfBirth' => 'Date of birth',
        'gender' => 'Gender',
        'stateOfOrigin' => 'State of origin',
        'phoneNumber' => 'Phone number',
        'guardianName' => 'Next of kin',
        'guardianPhone' => "Next of kin's phone",
    ];

    /** Once set, a student cannot change these themselves (the registry can). */
    private const SET_ONCE = ['dateOfBirth', 'gender', 'stateOfOrigin'];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly AuditService $audit,
    ) {}

    /** @return array{complete: bool, missing: list<array{field: string, label: string}>, values: array<string, mixed>} */
    public function check(Student $student): array
    {
        $student->refresh()->load('user');
        $values = [
            'passportPhoto' => $student->passport_photo ?: $student->user?->avatar,
            'dateOfBirth' => $student->date_of_birth ? Carbon::parse($student->date_of_birth)->toDateString() : null,
            'gender' => $student->gender,
            'stateOfOrigin' => $student->state_of_origin,
            'lgaOfOrigin' => $student->lga_of_origin,
            'phoneNumber' => $student->user?->phone_number,
            'guardianName' => $student->guardian_name,
            'guardianPhone' => $student->guardian_phone,
            'guardianEmail' => $student->guardian_email,
            'guardianAddress' => $student->guardian_address,
        ];
        $missing = [];
        foreach (self::REQUIRED as $field => $label) {
            if (trim((string) ($values[$field] ?? '')) === '') {
                $missing[] = ['field' => $field, 'label' => $label];
            }
        }

        return ['complete' => $missing === [], 'missing' => $missing, 'values' => $values];
    }

    /** @param  array<string, mixed>  $data */
    public function update(Student $student, array $data, bool $self, int $actorId): array
    {
        $before = $this->check($student)['values'];
        if ($self) {
            foreach (self::SET_ONCE as $f) {
                $new = $f === 'gender' ? strtoupper((string) ($data[$f] ?? '')) : (string) ($data[$f] ?? '');
                if (array_key_exists($f, $data) && trim((string) ($before[$f] ?? '')) !== '' && $new !== (string) $before[$f]) {
                    abort(Response::HTTP_UNPROCESSABLE_ENTITY, self::REQUIRED[$f].' is already on your record; ask the registry to change it.');
                }
            }
        }
        $cols = ['dateOfBirth' => 'date_of_birth', 'gender' => 'gender', 'stateOfOrigin' => 'state_of_origin', 'lgaOfOrigin' => 'lga_of_origin',
            'guardianName' => 'guardian_name', 'guardianPhone' => 'guardian_phone', 'guardianEmail' => 'guardian_email', 'guardianAddress' => 'guardian_address'];
        $update = [];
        foreach ($cols as $f => $col) {
            if (array_key_exists($f, $data)) {
                $update[$col] = $f === 'gender' && $data[$f] !== null ? strtoupper((string) $data[$f]) : $data[$f];
            }
        }
        DB::transaction(function () use ($student, $update, $data) {
            if ($update !== []) {
                DB::table('students')->where('id', $student->id)->update($update + ['updated_at' => now()]);
            }
            if (array_key_exists('phoneNumber', $data)) {
                DB::table('users')->where('id', $student->user_id)->update(['phone_number' => $data['phoneNumber'], 'updated_at' => now()]);
            }
        });
        $after = $this->check($student);
        $this->audit->log(['userId' => $actorId, 'action' => 'UPDATE', 'entityType' => 'Student', 'entityId' => $student->id,
            'oldValues' => array_intersect_key($before, $data), 'newValues' => array_intersect_key($after['values'], $data) + ['source' => $self ? 'COMPLETE_PROFILE' : 'ADMIN_PROFILE']]);

        return $after;
    }

    public function uploadPassport(Student $student, UploadedFile $file, \App\Models\User $actor): array
    {
        $doc = $this->documents->upload($student->id, 'PASSPORT', $file, $actor);
        $url = DocumentStorage::urlFor($doc->file_path, route('documents.download', ['document' => $doc->id]));
        DB::table('students')->where('id', $student->id)->update(['passport_photo' => $url, 'updated_at' => now()]);
        DB::table('users')->where('id', $student->user_id)->whereNull('avatar')->update(['avatar' => $url]);

        return $this->check($student);
    }
}
