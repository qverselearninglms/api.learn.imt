<?php

namespace App\Modules\Enrollment\Services;

use App\Models\Academic\Semester;
use App\Models\Course\CourseOffering;
use App\Models\Course\ProgramCourse;
use App\Models\Enrollment\StudentEnrollment;
use App\Models\Payment\FeeType;
use App\Models\Payment\Invoice;
use App\Models\User;
use App\Models\User\Student;
use App\Modules\Academic\Services\ActiveTermResolver;
use App\Modules\Admission\Services\EntryLevelResolver;
use App\Modules\Enrollment\Exceptions\EnrollmentException;
use App\Modules\Fee\Services\FeeGeneratorService;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * A fee paid to register courses (fee category REGISTRATION, 2026-12-05,
 * Digital Orientation: ₦5,000 to register IMT 101).
 *
 * - While it is unpaid a student can't register themselves: the registration
 *   gate lists it as a blocker with its invoice, and enrol refuses with
 *   REGISTRATION_FEE_UNPAID. An admin can still enrol a student directly.
 * - Paying it (or a waiver) registers the student's compulsory courses for
 *   their term, and each registration goes to the LMS as any other does.
 *
 * Which fee applies is the most specific active REGISTRATION fee type for
 * the student's programme, level, major program and the session.
 */
class RegistrationFeeService
{
    public const CATEGORY = 'REGISTRATION';

    public function __construct(private readonly FeeGeneratorService $fees)
    {
    }

    public function feeTypeFor(Student $student, ?int $sessionId): ?FeeType
    {
        $student->loadMissing('program');
        $majorProgramId = $student->program?->major_program_id;

        return FeeType::query()
            ->where('category', self::CATEGORY)->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('session_id')->when($sessionId !== null, fn ($q) => $q->orWhere('session_id', $sessionId)))
            ->where(fn ($q) => $q->whereNull('program_id')->orWhere('program_id', $student->program_id))
            ->where(fn ($q) => $q->whereNull('level_id')->when($student->current_level_id !== null, fn ($q) => $q->orWhere('level_id', $student->current_level_id)))
            ->where(fn ($q) => $q->whereNull('major_program_id')->when($majorProgramId !== null, fn ($q) => $q->orWhere('major_program_id', $majorProgramId)))
            ->orderByRaw('program_id IS NULL, level_id IS NULL, major_program_id IS NULL, session_id IS NULL')
            ->orderBy('id')
            ->first();
    }

    /** The student's invoice for the registration fee due this session, raised if missing; null when none applies. */
    public function invoiceFor(Student $student, ?int $sessionId): ?Invoice
    {
        $feeType = $this->feeTypeFor($student, $sessionId);
        if ($feeType === null) {
            return null;
        }

        // Billed against the fee's own session, as the fees page bills it (no duplicate invoice).
        return $this->fees->createInvoiceIfMissing((int) $student->user_id, $feeType->id, $feeType->session_id, (int) $student->user_id)->loadMissing(['feeType', 'session']);
    }

    public static function isSettled(Invoice $invoice): bool
    {
        return in_array($invoice->status, ['PAID', 'WAIVED'], true);
    }

    /** The registration gate's blocker for an unpaid registration fee, or null. */
    public function blocker(Student $student, Semester $semester): ?array
    {
        $invoice = $this->invoiceFor($student, (int) $semester->academic_session_id);
        if ($invoice === null || self::isSettled($invoice)) {
            return null;
        }

        return [
            'code' => 'REGISTRATION_FEE_UNPAID',
            'message' => sprintf('Pay the %s (₦%s) to register your courses.', $invoice->feeType?->name ?? 'registration fee', number_format((float) $invoice->balance(), 2)),
            'invoices' => [[
                'id' => $invoice->id, 'invoice_number' => $invoice->invoice_number,
                'session_name' => $invoice->session?->name ?? $semester->academicSession?->name ?? '',
                'fee_type' => $invoice->feeType?->name ?? 'Registration fee',
                'balance' => $invoice->balance(),
            ]],
        ];
    }

    /** Enrol's check when a student registers themselves. */
    public function assertPaid(Student $student, CourseOffering $offering): void
    {
        $invoice = $this->invoiceFor($student, (int) $offering->academic_session_id);
        if ($invoice !== null && ! self::isSettled($invoice)) {
            throw EnrollmentException::make('REGISTRATION_FEE_UNPAID', sprintf('Pay the %s (₦%s) to register your courses.', $invoice->feeType?->name ?? 'registration fee', number_format((float) $invoice->balance(), 2)), Response::HTTP_PAYMENT_REQUIRED);
        }
    }

    /**
     * After a registration-fee invoice clears: register the student's
     * compulsory courses open in their term. Never throws (it runs inside
     * the payment's own transaction); returns the offering ids registered.
     *
     * @return list<int>
     */
    public function onInvoiceSettled(Invoice $invoice): array
    {
        try {
            $invoice->loadMissing('feeType');
            if ($invoice->feeType?->category !== self::CATEGORY) {
                return [];
            }
            $student = Student::query()->with('program')->where('user_id', $invoice->user_id)->first();
            $user = User::query()->find($invoice->user_id);
            if ($student === null || $user === null) {
                return [];
            }

            $semester = app(ActiveTermResolver::class)->studentTerm($student)['semester'] ?? null;
            if ($semester === null || ($invoice->feeType->session_id !== null && (int) $invoice->feeType->session_id !== (int) $semester->academic_session_id)) {
                return [];
            }

            $byLevel = EntryLevelResolver::usesLevels($student->program);
            $compulsory = ProgramCourse::query()->where('program_id', $student->program_id)->where('is_required', true)
                ->when($byLevel, fn ($q) => $q->whereHas('course', fn ($c) => $c->where('level_id', $student->current_level_id)))
                ->pluck('course_id');
            $taken = StudentEnrollment::query()->where('student_id', $student->id)->pluck('offering_id');
            $offerings = CourseOffering::query()->where('semester_id', $semester->id)->where('status', 'OPEN')
                ->whereIn('course_id', $compulsory)->whereNotIn('id', $taken)->get();

            $registered = [];
            foreach ($offerings as $offering) {
                try {
                    app(EnrollmentService::class)->enroll($student->id, $offering->id, $semester->id, $user);
                    $registered[] = $offering->id;
                } catch (Throwable $e) {
                    Log::warning('Registration fee paid, but a compulsory course was not registered', ['studentId' => $student->id, 'offeringId' => $offering->id, 'error' => $e->getMessage()]);
                }
            }
            Log::info('Registration fee paid: compulsory courses registered', ['studentId' => $student->id, 'invoiceId' => $invoice->id, 'offeringIds' => $registered]);

            // LMS access: the student's Moodle account (made now if admission
            // couldn't) and every registration pushed; already-synced ones are skipped.
            if ($registered !== []) {
                try {
                    app(\App\Modules\MoodleSync\Services\MoodleSyncService::class)->onTuitionVerified($user->id);
                } catch (Throwable $e) {
                    Log::warning('Moodle sync after the registration fee failed', ['userId' => $user->id, 'error' => $e->getMessage()]);
                }
            }

            return $registered;
        } catch (Throwable $e) {
            Log::warning('Registering courses after the registration fee failed', ['invoiceId' => $invoice->id, 'error' => $e->getMessage()]);

            return [];
        }
    }
}
