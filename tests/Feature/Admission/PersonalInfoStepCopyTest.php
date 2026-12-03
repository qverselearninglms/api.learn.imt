<?php

namespace Tests\Feature\Admission;

use App\Modules\Admission\Services\AdmissionStepService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-18: a major program's own form had no Personal Information step,
 * so the server rejected applications for state, LGA, religion... The copy
 * migration gives it the standard step and questions (as Polynek has them).
 */
class PersonalInfoStepCopyTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_major_program_form_without_personal_info_gets_the_standard_step(): void
    {
        $u = substr(md5(uniqid('', true)), 0, 6);
        $mp = (int) DB::table('major_programs')->insertGetId(['code' => "PI$u", 'name' => "Major $u"]);
        $kept = (int) DB::table('major_programs')->insertGetId(['code' => "PK$u", 'name' => "Kept $u"]);
        foreach ([$mp, $kept] as $id) {
            DB::table('admission_step_definitions')->insert(['group' => 'FORM', 'step_key' => 'DOCUMENTS', 'step_order' => 3, 'label' => 'Documents', 'is_required' => true, 'is_active' => true, 'major_program_id' => $id, 'created_at' => now(), 'updated_at' => now()]);
        }
        // An admin's own Personal Information step with one custom question is left as it is, plus the missing standard ones.
        $own = (int) DB::table('admission_step_definitions')->insertGetId(['group' => 'FORM', 'step_key' => 'PERSONAL_INFO', 'step_order' => 1, 'label' => 'About you', 'is_required' => true, 'is_active' => false, 'major_program_id' => $kept, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('admission_form_fields')->insert(['admission_step_definition_id' => $own, 'key' => 'hometown', 'label' => 'Town', 'type' => 'TEXT', 'order' => 1, 'system_key' => 'hometown', 'is_required' => true, 'is_active' => true, 'locked_required' => true, 'width' => 'FULL', 'repeatable' => false, 'created_at' => now(), 'updated_at' => now()]);

        (require database_path('migrations/2026_11_18_000004_copy_personal_info_step_to_major_program_forms.php'))->up();

        $steps = app(AdmissionStepService::class)->resolveEffective('FORM', null, $mp);
        $this->assertSame('PERSONAL_INFO', $steps->first()->step_key, 'Personal Information comes first.');
        $keys = DB::table('admission_form_fields')->where('admission_step_definition_id', $steps->first()->id)->pluck('system_key')->all();
        foreach (['nationality', 'stateOfOrigin', 'lga', 'religion', 'dob', 'gender', 'hometown', 'hometownAddress', 'contactAddress'] as $k) {
            $this->assertContains($k, $keys);
        }

        $this->assertTrue((bool) DB::table('admission_step_definitions')->where('id', $own)->value('is_active'));
        $this->assertSame('About you', DB::table('admission_step_definitions')->where('id', $own)->value('label'));
        $this->assertSame(1, DB::table('admission_form_fields')->where('admission_step_definition_id', $own)->where('system_key', 'hometown')->count());
        $this->assertSame('Town', DB::table('admission_form_fields')->where('admission_step_definition_id', $own)->where('system_key', 'hometown')->value('label'));
        $this->assertSame(11, DB::table('admission_form_fields')->where('admission_step_definition_id', $own)->count());
    }
}
