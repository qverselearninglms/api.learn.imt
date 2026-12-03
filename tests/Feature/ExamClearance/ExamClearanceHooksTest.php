<?php

namespace Tests\Feature\ExamClearance;

use App\Modules\ExamClearance\Services\ExamClearanceSyncDispatcher;
use App\Modules\Fee\Services\PaymentService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** PaymentService hands the student to the exam-clearance re-sync, and a dispatcher failure never fails the payment flow. */
class ExamClearanceHooksTest extends TestCase
{
    use BuildsExamClearanceWorld;
    use DatabaseTransactions;

    public function test_waiving_a_tuition_invoice_triggers_the_re_sync_for_its_student(): void
    {
        $this->buildWorld();
        $student = $this->makeStudent();
        $invoice = $this->invoice($student, 100000, 0);

        $this->mock(ExamClearanceSyncDispatcher::class, fn ($m) => $m->shouldReceive('afterPayment')->once()->with($student->id));

        $waived = app(PaymentService::class)->waiveInvoice($invoice, 'Scholarship', $student->user_id);
        self::assertSame('WAIVED', $waived->status);
    }

    public function test_a_throwing_dispatcher_does_not_break_the_waiver(): void
    {
        $this->buildWorld();
        $student = $this->makeStudent();
        $invoice = $this->invoice($student, 100000, 0);

        $this->mock(ExamClearanceSyncDispatcher::class, fn ($m) => $m->shouldReceive('afterPayment')->andThrow(new \RuntimeException('boom')));

        self::assertSame('WAIVED', app(PaymentService::class)->waiveInvoice($invoice, 'Scholarship', $student->user_id)->status);
    }
}
