<?php

namespace Tests\Feature\Catalogue;

use App\Models\Academic\AcademicUnit;
use App\Models\Academic\AcademicUnitType;
use App\Models\Academic\Department;
use App\Models\Academic\Faculty;
use App\Models\Academic\Program;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/** GET /api/v1/catalogue/faculties — PolyNek-API-SCHEMA/catalogue/API_CONTRACT.md. */
class PublicCatalogueTest extends TestCase
{
    use DatabaseTransactions;

    private string $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->u = substr(md5(uniqid('', true)), 0, 8);
    }

    public function test_it_is_public_and_lists_active_faculties_with_their_active_programmes(): void
    {
        $faculty = $this->faculty('Bus', true, 'Business programmes.');
        $dept = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Accountancy {$this->u}", 'code' => "D{$this->u}"]);
        $nd = $this->program(['department_id' => $dept->id, 'name' => "ND Accountancy {$this->u}", 'program_category' => 'NATIONAL_DIPLOMA']);
        $this->program(['department_id' => $dept->id, 'name' => "Retired {$this->u}", 'is_active' => false]);

        $response = $this->getJson('/api/v1/catalogue/faculties')
            ->assertOk()
            ->assertHeader('Cache-Control', 'max-age=300, public');

        $entry = $this->entry($response->json('data'), $faculty->id);
        $this->assertNotNull($entry);
        $this->assertSame('Business programmes.', $entry['description']);
        $this->assertSame([[
            'id' => $nd->id,
            'name' => "ND Accountancy {$this->u}",
            'code' => $nd->code,
            'programCategory' => 'NATIONAL_DIPLOMA',
            'durationYears' => 2,
            'departmentName' => "Accountancy {$this->u}",
        ]], $entry['programs']);
    }

    public function test_inactive_faculties_and_departments_are_hidden(): void
    {
        $hidden = $this->faculty('Old', false);
        $faculty = $this->faculty('Eng', true);
        $closed = Department::query()->create(['faculty_id' => $faculty->id, 'name' => "Closed {$this->u}", 'code' => "C{$this->u}", 'is_active' => false]);
        $this->program(['department_id' => $closed->id, 'name' => "Hidden {$this->u}"]);

        $data = $this->getJson('/api/v1/catalogue/faculties')->assertOk()->json('data');

        $this->assertNull($this->entry($data, $hidden->id));
        $this->assertSame([], $this->entry($data, $faculty->id)['programs']);
    }

    public function test_a_programme_without_a_department_is_listed_under_its_faculty_node(): void
    {
        $faculty = $this->faculty('Art', true);
        $typeId = AcademicUnitType::query()->first()?->id
            ?? AcademicUnitType::query()->create(['code' => "T{$this->u}", 'label' => 'Test'])->id;
        $node = AcademicUnit::query()->create(['type_id' => $typeId, 'name' => "Art node {$this->u}", 'faculty_id' => $faculty->id]);
        $direct = $this->program(['department_id' => null, 'parent_academic_unit_id' => $node->id, 'name' => "HND Design {$this->u}"]);

        $data = $this->getJson('/api/v1/catalogue/faculties')->assertOk()->json('data');

        $programs = $this->entry($data, $faculty->id)['programs'];
        $this->assertSame([$direct->id], array_column($programs, 'id'));
        $this->assertNull($programs[0]['departmentName']);
    }

    public function test_it_never_exposes_contact_or_staff_fields(): void
    {
        $faculty = $this->faculty('Fin', true);
        $faculty->update(['email' => 'dean@test.local', 'phone_number' => '08000000000']);

        $entry = $this->entry($this->getJson('/api/v1/catalogue/faculties')->assertOk()->json('data'), $faculty->id);

        $this->assertSame(['id', 'name', 'code', 'description', 'programs'], array_keys($entry));
    }

    private function faculty(string $name, bool $active, ?string $description = null): Faculty
    {
        return Faculty::query()->create([
            'name' => "$name {$this->u}",
            'code' => substr($name[0].$this->u, 0, 10),
            'description' => $description,
            'is_active' => $active,
        ]);
    }

    /** @param array<string, mixed> $attributes */
    private function program(array $attributes): Program
    {
        static $n = 0;
        $n++;

        return Program::query()->create($attributes + [
            'code' => substr("P{$n}{$this->u}", 0, 20),
            'degree_type' => 'ND',
            'duration_years' => 2,
            'min_credit_units' => 60,
        ]);
    }

    /** @param list<array<string, mixed>> $data */
    private function entry(array $data, int $facultyId): ?array
    {
        foreach ($data as $row) {
            if ($row['id'] === $facultyId) {
                return $row;
            }
        }

        return null;
    }
}
