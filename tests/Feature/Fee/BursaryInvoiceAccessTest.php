<?php

namespace Tests\Feature\Fee;

use App\Models\Auth\Role;
use App\Models\Auth\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * B18 (2026-09-25, found live) — BURSARY holds fee-management.view/manage/
 * waive and every financial-* permission, more than plain ADMIN on this
 * module, yet GET /fees/invoices 403'd because it only ever checked
 * hasAnyRole(['admin', 'staff']) by name (AuthorizesFee::requireStaff()),
 * never the permission its own catalog entry grants. Fixed via the new
 * requireStaffOrPermission() helper.
 */
class BursaryInvoiceAccessTest extends TestCase
{
    use DatabaseTransactions;

    private function bursary(): User
    {
        $u = 'bur' . substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'Bursary', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $user->id, 'role_id' => Role::query()->where('name', 'bursary')->value('id')]);

        return $user->fresh();
    }

    public function test_bursary_gets_200_on_invoices_list(): void
    {
        $bursary = $this->bursary();

        $this->actingAs($bursary, 'api')->getJson('/api/v1/fees/invoices')->assertOk();
    }

    public function test_a_caller_with_neither_role_nor_permission_still_gets_403(): void
    {
        $u = 'stu' . substr(md5(uniqid('', true)), 0, 8);
        $student = User::query()->create(['email' => "$u@test.local", 'username' => $u, 'first_name' => 'S', 'last_name' => $u, 'password_hash' => bcrypt('x')]);
        UserRole::query()->create(['user_id' => $student->id, 'role_id' => Role::query()->where('name', 'student')->value('id')]);

        $this->actingAs($student->fresh(), 'api')->getJson('/api/v1/fees/invoices')->assertForbidden();
    }
}
