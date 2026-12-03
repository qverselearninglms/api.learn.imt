<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Admission\AdmissionCycle;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class OpenAdmissionSessionListTest extends TestCase
{
    use DatabaseTransactions;

    public function test_applicant_can_list_open_cycles_with_their_linked_session(): void
    {
        $tag = substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create([
            'email' => "$tag@test.local",
            'username' => $tag,
            'first_name' => 'Applicant',
            'last_name' => $tag,
            'password_hash' => bcrypt('x'),
        ]);
        $session = AcademicSession::query()->create([
            'name' => "S$tag",
            'start_date' => now(),
            'end_date' => now()->addYear(),
            'is_active' => false,
        ]);
        AdmissionCycle::query()->create([
            'session_id' => $session->id,
            'status' => 'OPEN',
            'application_start_date' => now(),
            'application_end_date' => null,
            'require_documents' => true,
            'required_documents' => ['O\'LEVEL'],
        ]);

        $response = $this->actingAs($user, 'api')
            ->getJson('/api/v1/admissions/cycles?status=OPEN&include=session')
            ->assertOk()
            ->assertJsonPath('data.0.status', 'OPEN')
            ->assertJsonPath('data.0.academic_session_id', $session->id)
            ->assertJsonPath('data.0.session.id', $session->id)
            ->assertJsonPath('data.0.session.name', $session->name)
            ->assertJsonPath('data.0.session.is_active', false);

        $this->assertSame(1, $response->json('meta.count'));
    }

    public function test_applicant_cannot_read_closed_or_unexpanded_cycle_lists(): void
    {
        $tag = substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create([
            'email' => "$tag@test.local",
            'username' => $tag,
            'first_name' => 'Applicant',
            'last_name' => $tag,
            'password_hash' => bcrypt('x'),
        ]);

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/admissions/cycles')
            ->assertForbidden();

        $this->actingAs($user, 'api')
            ->getJson('/api/v1/admissions/cycles?status=CLOSED&include=session')
            ->assertForbidden();
    }
}
