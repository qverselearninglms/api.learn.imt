<?php

/*
|--------------------------------------------------------------------------
| odl.esut.api -> this app: where every old column goes
|--------------------------------------------------------------------------
| One entry per column of every table of the old database
| (odl.esut.api database/schema/mysql-schema.sql). The super admin
| "Structure" screen (GET /system/legacy-migration/schema-compare) and the
| preflight step compare this map with the LIVE old database and with this
| app's schema:
|
|   - an old column that is not listed here      -> UNMAPPED_COLUMN (error)
|   - an old table that is not listed here       -> UNMAPPED_TABLE (error)
|   - a target "table.column" that does not exist -> MISSING_TARGET (error)
|   - old values longer than the target column    -> DATA_TOO_LONG (error),
|     checked on the real data, not just the declared sizes
|
| Every old row is ALSO copied verbatim by the "archive" step
| (legacy_archive_rows), so "archive:" columns are kept, just not in a
| dedicated column of the new app.
|
| Destination syntax (a string, or a list of them):
|   'table.column'            copied into that column (maybe normalised)
|   'custom:table.column.key' stored under a key of a JSON column
|   'derived: why'            used to compute something else (described)
|   'archive: why'            only in legacy_archive_rows (and the Credo archive)
|   'secret: why'             deliberately not copied anywhere
| tests/Unit/LegacyMigration/LegacySchemaMapTest.php fails if a column of
| tests/Fixtures/legacy_odl_schema.sql is missing here or a target is wrong.
*/

$created = ['created_at' => 'archive: row timestamp', 'updated_at' => 'archive: row timestamp'];
$softDeleted = ['deleted_at' => 'derived: soft-deleted rows are not migrated into live tables; they are kept in the archive'];

$person = [
    'id' => 'derived: legacy_id_map (old id -> new users.id / students.id)',
    'last_name' => 'users.last_name',
    'first_name' => 'users.first_name',
    'other_name' => 'users.middle_name',
    'username' => ['users.username', 'derived: only used when there is no reg number'],
    'role' => 'derived: roles (config legacy_migration.roles)',
    'start_year' => 'derived: admission session when academic_session is empty',
    'program' => 'derived: programme type (DEGREE/PGD/MSC/PHD) -> students.program_id',
    'program_id' => 'derived: Moodle category id -> programs (legacy_id_map moodle_category)',
    'level' => 'students.current_level_id',
    'academic_session' => ['derived: admission session, tuition session of the person', 'admissions.session_id'],
    'faculty_id' => 'derived: through the department',
    'department_id' => ['students.program_id', 'lecturers.department_id', 'staff.department_id'],
    'nationality' => ['students.nationality', 'admission_applications.nationality', 'lecturers.nationality'],
    'state' => ['students.state_of_origin', 'admission_applications.state_of_origin', 'lecturers.state_of_origin'],
    'phone_number' => ['users.phone_number', 'admission_applications.phone_number'],
    'email' => ['users.email', 'admission_applications.email'],
    'gender' => ['students.gender', 'admission_applications.gender', 'lecturers.gender'],
    'password' => 'users.password_hash',
    'reference' => 'archive: application-fee Credo reference; the fee itself is credited from payment_logs and application_payment_status',
    'amount' => 'archive: application-fee amount; the fee itself is credited from payment_logs and application_payment_status',
    'reg_number' => ['students.matric_number', 'users.username'],
    'is_applied' => 'derived: applicants are the rows with an application form',
    'reason_for_denial' => 'admission_applications.review_comments',
    'admission_status' => ['admission_applications.status', 'admissions.status', 'students.status'],
    'acceptance_fee_payment_status' => 'derived: ACCEPTANCE invoice (invoices.status / amount_paid)',
    'tuition_amount_paid' => 'invoices.amount_paid',
    'tuition_payment_status' => 'derived: TUITION invoice (invoices.status / amount_paid)',
    'application_payment_status' => 'derived: APPLICATION invoice (invoices.status / amount_paid)',
    'created_at' => ['users.created_at', 'students.admission_date'],
    'updated_at' => 'admissions.admission_date',
] + $softDeleted;

$form = [
    'id' => 'custom:admission_applications.custom_fields.legacyApplicationFormId',
    'user_id' => 'derived: the application_payments person',
    'gender' => ['admission_applications.gender', 'students.gender'],
    'lga' => ['admission_applications.lga_of_origin', 'students.lga_of_origin'],
    'hometown' => 'admission_applications.hometown',
    'hometown_address' => ['admission_applications.hometown_address', 'students.permanent_address'],
    'contact_address' => ['admission_applications.contact_address', 'students.contact_address'],
    'religion' => ['admission_applications.religion', 'students.religion'],
    'disability' => ['admission_applications.disability', 'admission_applications.has_disability'],
    'other_disability' => 'admission_applications.disability',
    'dob' => ['admission_applications.date_of_birth', 'students.date_of_birth'],
    'sponsor_name' => ['admission_applications.sponsor_name', 'students.guardian_name'],
    'sponsor_relationship' => 'admission_applications.sponsor_relationship',
    'sponsor_phone_number' => ['admission_applications.sponsor_phone_number', 'students.guardian_phone'],
    'sponsor_email' => ['admission_applications.sponsor_email', 'students.guardian_email'],
    'sponsor_contact_address' => ['admission_applications.sponsor_contact_address', 'students.guardian_address'],
    'awaiting_result' => 'admission_applications.awaiting_result',
    'passport' => ['students.passport_photo', 'custom:admission_applications.custom_fields.passport'],
    'has_sponsor' => 'admission_applications.has_sponsor',
    'next_of_kin_name' => ['admission_applications.next_of_kin_name', 'students.guardian_name'],
    'next_of_kin_relationship' => 'admission_applications.next_of_kin_relationship',
    'next_of_kin_phone_number' => ['admission_applications.next_of_kin_phone_number', 'students.guardian_phone'],
    'is_next_of_kin_primary_contact' => 'admission_applications.is_next_of_kin_primary_contact',
    'next_of_kin_alternate_phone_number' => 'admission_applications.next_of_kin_alt_phone',
    'next_of_kin_email' => ['admission_applications.next_of_kin_email', 'students.guardian_email'],
    'next_of_kin_address' => ['admission_applications.next_of_kin_address', 'students.guardian_address'],
    'next_of_kin_occupation' => 'admission_applications.next_of_kin_occupation',
    'next_of_kin_workplace' => 'admission_applications.next_of_kin_workplace',
    'first_sitting_type' => 'admission_applications.first_sitting_type',
    'first_sitting_year' => 'admission_applications.first_sitting_year',
    'first_sitting_exam_number' => 'admission_applications.first_sitting_exam_number',
    'second_sitting_type' => 'admission_applications.second_sitting_type',
    'second_sitting_year' => 'admission_applications.second_sitting_year',
    'second_sitting_exam_number' => 'admission_applications.second_sitting_exam_number',
    'startTerm' => 'admission_applications.start_term',
    'agreeToTerms' => 'admission_applications.agreed_to_terms',
    'first_sitting_result' => 'custom:admission_applications.custom_fields.firstSittingResult',
    'second_sitting_result' => 'custom:admission_applications.custom_fields.secondSittingResult',
    'other_documents' => 'custom:admission_applications.custom_fields.otherDocuments',
    'degree_transcript' => 'custom:admission_applications.custom_fields.degreeTranscript',
    'personalStatement' => 'custom:admission_applications.custom_fields.personalStatement',
    'workExperience' => 'custom:admission_applications.custom_fields.workExperience',
    'currentPosition' => 'custom:admission_applications.custom_fields.currentPosition',
    'company' => 'custom:admission_applications.custom_fields.company',
    // Everything else on the form, under its original name.
    'program_id' => 'custom:admission_applications.custom_fields.legacyForm',
    'first_sitting' => 'custom:admission_applications.custom_fields.legacyForm',
    'second_sitting' => 'custom:admission_applications.custom_fields.legacyForm',
    'undergraduateDegree' => 'custom:admission_applications.custom_fields.legacyForm',
    'university' => 'custom:admission_applications.custom_fields.legacyForm',
    'gpa' => 'custom:admission_applications.custom_fields.legacyForm',
    'graduationYear' => 'custom:admission_applications.custom_fields.legacyForm',
    'yearsOfExperience' => 'custom:admission_applications.custom_fields.legacyForm',
    'program' => 'custom:admission_applications.custom_fields.legacyForm',
    'studyMode' => 'custom:admission_applications.custom_fields.legacyForm',
    'careerGoals' => 'custom:admission_applications.custom_fields.legacyForm',
    'first_school_leaving' => 'custom:admission_applications.custom_fields.legacyForm',
    'o_level' => 'custom:admission_applications.custom_fields.legacyForm',
    'degree' => 'custom:admission_applications.custom_fields.legacyForm',
    'college' => 'custom:admission_applications.custom_fields.legacyForm',
    'ond' => 'custom:admission_applications.custom_fields.legacyForm',
    'hnd' => 'custom:admission_applications.custom_fields.legacyForm',
    'masters' => 'custom:admission_applications.custom_fields.legacyForm',
    'phd' => 'custom:admission_applications.custom_fields.legacyForm',
    'professional' => 'custom:admission_applications.custom_fields.legacyForm',
    'academic_session' => 'custom:admission_applications.custom_fields.legacyForm',
] + $created + $softDeleted;

$archiveAll = fn (array $columns, string $why) => array_fill_keys($columns, "archive: $why");

return [
    // Laravel's own tables: nothing a student or the bursary needs.
    'framework_tables' => ['migrations', 'failed_jobs', 'password_reset_tokens', 'personal_access_tokens', 'migration_locks'],

    // Never written to the archive (replaced by a marker). Login hashes go to users.password_hash.
    'secret_columns' => ['password', 'remember_token', 'token'],

    'tables' => [
        'application_payments' => $person + [
            'other_name' => 'users.middle_name',
            'dob' => ['students.date_of_birth', 'admission_applications.date_of_birth'],
            'current_academic_session' => 'derived: the person\'s current session (tuition credit, admission session)',
            'progress_status' => 'archive: old admission stepper position; the new stepper recomputes it from paid invoices and the form',
            'has_sponsor' => 'admission_applications.has_sponsor',
            'academic_semester' => 'archive: semester the person was last in',
            // Present in the live old database (not in the original schema
            // dump): active / inactive / graduated / suspended.
            'status' => 'students.status',
        ],

        'users' => $person + [
            'academic_semester' => 'archive: semester the person was last in',
            'is_moved' => 'archive: old flag for rows copied from users2',
            'status' => ['staff.is_active', 'lecturers.is_active'],
        ],

        'admins' => [
            'id' => 'derived: legacy_id_map (admins -> users / staff)',
            'first_name' => 'users.first_name',
            'last_name' => 'users.last_name',
            'email' => 'users.email',
            'password' => 'users.password_hash',
        ] + $created + $softDeleted,

        'application_forms' => $form,

        'payment_logs' => [
            'id' => 'legacy_credo_payments.legacy_id',
            'user_id' => 'legacy_credo_payments.legacy_user_id',
            'payment_type' => ['legacy_credo_payments.payment_type', 'derived: fee category APPLICATION / ACCEPTANCE / TUITION (legacy_credo_payments.fee_category)'],
            'amount' => ['legacy_credo_payments.amount', 'payments.amount'],
            'reference' => ['legacy_credo_payments.reference', 'payments.gateway_transaction_id'],
            'status' => 'legacy_credo_payments.status',
            'mode' => 'legacy_credo_payments.mode',
            'academic_session' => 'legacy_credo_payments.academic_session',
            'academic_semester' => 'legacy_credo_payments.academic_semester',
            'created_at' => ['legacy_credo_payments.legacy_created_at', 'payments.paid_at'],
            'updated_at' => 'legacy_credo_payments.legacy_updated_at',
            'deleted_at' => 'legacy_credo_payments.legacy_deleted_at',
        ],

        // The second Credo flow (paying_for / payment_status = 1 when verified).
        'enrollments' => [
            'id' => 'legacy_credo_payments.legacy_id',
            'reg_number' => 'legacy_credo_payments.legacy_reg_number',
            'email' => 'legacy_credo_payments.legacy_email',
            'paying_for' => ['legacy_credo_payments.payment_type', 'derived: fee category APPLICATION / ACCEPTANCE / TUITION (legacy_credo_payments.fee_category)'],
            'amount' => ['legacy_credo_payments.amount', 'payments.amount'],
            'reference' => ['legacy_credo_payments.reference', 'payments.gateway_transaction_id'],
            'payment_status' => 'legacy_credo_payments.status',
            'academic_session' => 'legacy_credo_payments.academic_session',
            'created_at' => ['legacy_credo_payments.legacy_created_at', 'payments.paid_at'],
            'updated_at' => 'legacy_credo_payments.legacy_updated_at',
        ] + $archiveAll(['first_name', 'last_name', 'phone', 'department', 'programme', 'gender'], 'payer details at payment time; the person is matched by reg number / email'),

        'faculties' => [
            'id' => 'derived: legacy_id_map faculties',
            'faculty_name' => 'faculties.name',
            'faculty_code' => 'faculties.code',
            'status' => 'archive: old active flag',
        ] + $created,

        'departments' => [
            'id' => 'derived: legacy_id_map departments',
            'faculty_id' => 'departments.faculty_id',
            'department_name' => 'departments.name',
            'department_code' => 'departments.code',
            'status' => 'archive: old active flag',
        ] + $created,

        'academic_sessions' => [
            'id' => 'derived: sessions are matched by name',
            'name' => 'academic_sessions.name',
            'status' => 'archive: old active flag (the current session is chosen in Academic Calendar, never by the import)',
        ] + $created,

        'academic_semesters' => [
            'id' => 'derived: semesters are matched by name',
            'name' => 'semesters.name',
            'status' => 'archive: old active flag',
        ] + $created,

        'courses' => [
            'id' => 'derived: legacy_id_map courses',
            'course_title' => 'courses.title',
            'course_code' => 'courses.code',
            'description' => 'courses.description',
            'image_url' => 'archive: Moodle course image',
        ] + $created,

        'course_categories' => [
            'id' => 'derived: curriculum slot (department, level, semester)',
            'faculty_id' => 'derived: through the department',
            'department_id' => ['courses.owning_department_id', 'program_courses.program_id'],
            'level' => 'courses.level_id',
            'semester' => 'courses.curriculum_semester',
            'short_code' => 'archive: Moodle category short code',
        ] + $created,

        'course_assignments' => [
            'id' => 'derived: one program_courses row per course and programme',
            'course_id' => 'program_courses.course_id',
            'course_category_id' => 'derived: programme, level and semester of the course',
            'credit_load' => 'courses.credit_units',
        ] + $created,

        'student_course_enrolments' => [
            'id' => 'derived: legacy_id_map student_course_enrolments',
            'user_id' => 'student_enrollments.student_id',
            'course_id' => 'student_enrollments.offering_id',
            'credit_load' => 'archive: the course carries its credit units',
            'created_at' => 'student_enrollments.enrolled_at',
            'updated_at' => 'archive: row timestamp',
        ],

        'tutor_course_assignment' => [
            'id' => 'derived: legacy_id_map tutor_course_assignment',
            'tutor_id' => 'course_offering_lecturers.lecturer_id',
            'course_id' => 'course_offering_lecturers.offering_id',
            'academic_session' => 'course_offerings.academic_session_id',
            'academic_semester' => 'course_offerings.semester_id',
            'program_id' => 'archive: Moodle category of the assignment',
            'program_title' => 'archive: Moodle category name',
            'type' => 'archive: assignment type; every imported tutor is the primary lecturer',
        ] + $created,

        'student_results' => [
            'id' => 'custom:grades.flags.legacyResultId',
            'user_id' => 'grades.student_id',
            'course_id' => 'grades.course_id',
            'course_code' => 'derived: course match when course_id is unknown',
            'course_title' => 'archive: course title at the time',
            'credit_load' => 'archive: credit load at the time (the course carries it now)',
            'quality_point' => 'custom:grades.flags.legacyQualityPoint',
            'level' => 'archive: level at the time',
            'session' => 'grades.semester_id',
            'semester' => 'grades.semester_id',
            'assignment' => 'grades.ca_score',
            'quiz' => 'grades.ca_score',
            'in_course' => 'grades.ca_score',
            'exam' => 'grades.exam_score',
            'bonus_points_applied' => 'archive: bonus points already included in the score',
            'score' => 'grades.total_score',
            'grade' => ['grades.grade_point', 'custom:grades.flags.legacyGrade'],
            'remarks' => 'grades.remarks',
            'status' => 'grades.status',
            'date_of_result' => 'grades.published_at',
            'batch_id' => 'archive: old import batch',
            'imported_from' => 'archive: old import source',
        ] + $created,

        // No live data: old copies, logs and reference lists, kept in the archive.
        'users2' => $archiveAll(['id', 'first_name', 'last_name', 'login', 'email', 'phone', 'reg_number', 'level', 'department_id', 'is_enroll', 'email_verified_at', 'created_at', 'updated_at', 'deleted_at'], 'old Moodle import table, superseded by users (is_moved)')
            + ['password' => 'secret: old copy of a hash that is carried over from users', 'remember_token' => 'secret: session token'],
        'application_payments2' => $archiveAll(['id', 'last_name', 'first_name', 'other_name', 'username', 'role', 'program', 'level', 'academic_session', 'faculty_id', 'department_id', 'nationality', 'state', 'address', 'phone_number', 'email', 'gender', 'dob', 'reference', 'amount', 'reg_number', 'is_applied', 'reason_for_denial', 'admission_status', 'acceptance_fee_payment_status', 'tuition_amount_paid', 'tuition_payment_status', 'application_payment_status', 'created_at', 'updated_at', 'deleted_at', 'hometown_address', 'lga', 'residential_address', 'religion', 'disability', 'other_disability'], 'old backup copy of application_payments')
            + ['password' => 'secret: old copy of a hash that is carried over from application_payments'],
        'feedbacks' => $archiveAll(['id', 'user_id', 'user_role', 'to_email', 'sender_email', 'category', 'subject', 'message', 'created_at', 'updated_at'], 'support messages sent from the old portal'),
        'grade_backups' => $archiveAll(['id', 'migration_run_id', 'user_id', 'course_id', 'grade_item_id', 'final_grade', 'raw_grade', 'time_modified', 'created_at'], 'Moodle grade backups taken by the old session roll-over'),
        'migration_runs' => $archiveAll(['id', 'academic_year_from', 'academic_year_to', 'started_at', 'completed_at', 'status', 'created_by'], 'old session roll-over log'),
        'states' => $archiveAll(['id', 'name', 'created_at', 'updated_at'], 'reference list; this app has its own (Demographics)'),
        'local_governments' => $archiveAll(['id', 'name', 'state_id', 'created_at', 'updated_at'], 'reference list; this app has its own (Demographics)'),
    ],
];
