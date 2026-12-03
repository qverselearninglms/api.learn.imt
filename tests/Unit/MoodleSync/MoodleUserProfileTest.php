<?php

namespace Tests\Unit\MoodleSync;

use App\Modules\MoodleSync\Support\MoodleUserProfile;
use PHPUnit\Framework\TestCase;

class MoodleUserProfileTest extends TestCase
{
    public function test_admitted_in_the_old_portal_when_it_has_a_reg_number(): void
    {
        $a = MoodleUserProfile::admission(null, null, [], [(object) ['id' => 7, 'reg_number' => 'ESUT/2024/1', 'admission_status' => 'ADMITTED']]);

        $this->assertSame('ADMITTED', $a['status']);
        $this->assertStringContainsString('not imported', $a['detail']);
    }

    public function test_pending_portal_application(): void
    {
        $a = MoodleUserProfile::admission(null, (object) ['application_number' => 'APP1', 'status' => 'under_review'], [], []);

        $this->assertSame('PENDING', $a['status']);
    }

    public function test_portal_invoices_show_what_is_owed(): void
    {
        $p = MoodleUserProfile::payments([
            (object) ['amount' => 50000, 'amount_paid' => 50000, 'status' => 'PAID'],
            (object) ['amount' => 100000, 'amount_paid' => 40000, 'status' => 'PARTIALLY_PAID'],
            (object) ['amount' => 9999, 'amount_paid' => 0, 'status' => 'CANCELLED'],
        ], []);

        $this->assertSame('OUTSTANDING', $p['status']);
        $this->assertStringContainsString('1 of 2', $p['detail']);
        $this->assertStringContainsString('60,000.00', $p['detail']);
    }

    public function test_old_portal_flags_when_there_are_no_invoices(): void
    {
        $p = MoodleUserProfile::payments([], [(object) [
            'id' => 1, 'application_payment_status' => 'FULLY_PAID', 'acceptance_fee_payment_status' => 'PAID', 'tuition_payment_status' => '1',
        ]]);

        $this->assertSame('ALL_PAID', $p['status']);
    }

    public function test_account_only_in_old_portal(): void
    {
        $a = MoodleUserProfile::account([], null, [(object) ['id' => 1]], [], [], 'student');

        $this->assertSame('OLD_PORTAL_ONLY', $a['status']);
    }

    public function test_portal_account_with_another_email(): void
    {
        $a = MoodleUserProfile::account([(object) ['id' => 3, 'email' => 'a@x.ng', 'is_active' => true]], null, [], [], [3 => ['admin']], 'manager', 'b@y.ng');

        $this->assertSame('PORTAL_ACCOUNT', $a['status']);
        $this->assertStringContainsString('a@x.ng', $a['summary']);
    }
}
