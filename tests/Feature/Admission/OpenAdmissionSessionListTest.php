<?php

namespace Tests\Feature\Admission;

use App\Models\Academic\AcademicSession;
use App\Models\Academic\MajorProgram;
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
            ->assertOk();

        $cycle = collect($response->json('data'))->firstWhere('academic_session_id', $session->id);
        $this->assertNotNull($cycle);
        $this->assertSame('OPEN', $cycle['status']);
        $this->assertSame($session->id, $cycle['session']['id']);
        $this->assertSame($session->name, $cycle['session']['name']);
        $this->assertFalse($cycle['session']['is_active']);
        $this->assertSame(count($response->json('data')), $response->json('meta.count'));
    }

    /**
     * 2026-12-08: the only open cycle was in a major program's own session
     * (Digital Orientation), and an applicant who hadn't picked a major
     * program yet was told admissions were closed.
     */
    public function test_applicant_sees_an_open_cycle_in_a_major_programs_own_session(): void
    {
        $tag = substr(md5(uniqid('', true)), 0, 8);
        $user = User::query()->create(['email' => "$tag@test.local", 'username' => $tag, 'first_name' => 'Applicant', 'last_name' => $tag, 'password_hash' => bcrypt('x')]);
        $major = MajorProgram::query()->create(['code' => "M$tag", 'name' => "Major $tag"]);
        $other = MajorProgram::query()->create(['code' => "O$tag", 'name' => "Other $tag"]);
        $session = AcademicSession::query()->create(['name' => "S$tag", 'start_date' => now(), 'end_date' => now()->addYear(), 'is_active' => true, 'major_program_id' => $major->id]);
        $cycle = AdmissionCycle::query()->create(['session_id' => $session->id, 'status' => 'OPEN', 'application_start_date' => now(), 'application_end_date' => null]);

        $ids = fn (string $query) => collect($this->actingAs($user, 'api')->getJson("/api/v1/admissions/cycles?status=OPEN&include=session$query")->assertOk()->json('data'))->pluck('id');

        $this->assertTrue($ids('')->contains($cycle->id), 'no major program picked: every open cycle');
        $this->assertTrue($ids("&majorProgramId={$major->id}")->contains($cycle->id), 'its own major program');
        $this->assertFalse($ids("&majorProgramId={$other->id}")->contains($cycle->id), 'not another major program');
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
