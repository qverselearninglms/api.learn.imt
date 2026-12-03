<?php

namespace Tests\Feature\Admission;

use App\Modules\InstanceReset\InstanceDefaultsSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * 2026-11-19: after an instance reset, ESUT's application form steps had no
 * questions (Polynek's had the standard ones), and the steps were under the
 * old lowercase keys. The repair migration and the reset seeder both
 * restore the standard questions to empty steps and leave admin-edited
 * steps alone.
 */
class StandardFormQuestionsRestoreTest extends TestCase
{
    use DatabaseTransactions;

    private function step(int $majorProgramId, string $key, int $order): int
    {
        return (int) DB::table('admission_step_definitions')->insertGetId([
            'group' => 'FORM', 'step_key' => $key, 'step_order' => $order, 'label' => $key,
            'is_required' => true, 'is_active' => true, 'major_program_id' => $majorProgramId,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_the_repair_migration_restores_empty_steps_and_keeps_admin_ones(): void
    {
        $u = substr(md5(uniqid('', true)), 0, 6);
        $mp = (int) DB::table('major_programs')->insertGetId(['code' => "SF$u", 'name' => "Major $u"]);

        $legacy = $this->step($mp, 'personal_information', 1);
        $documents = $this->step($mp, 'DOCUMENTS', 4);
        $nextOfKin = $this->step($mp, 'NEXT_OF_KIN', 3);
        DB::table('admission_form_fields')->insert([
            'admission_step_definition_id' => $nextOfKin, 'key' => 'guardian', 'label' => 'Guardian', 'type' => 'TEXT',
            'order' => 1, 'is_required' => false, 'is_active' => true, 'locked_required' => false, 'width' => 'FULL',
            'repeatable' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);

        (require database_path('migrations/2026_11_19_000001_restore_standard_admission_form_questions.php'))->up();

        $this->assertSame('PERSONAL_INFO', DB::table('admission_step_definitions')->where('id', $legacy)->value('step_key'));
        $personal = DB::table('admission_form_fields')->where('admission_step_definition_id', $legacy)->pluck('system_key')->all();
        foreach (['nationality', 'stateOfOrigin', 'lga', 'religion', 'dob', 'gender', 'hometown', 'hometownAddress', 'contactAddress'] as $k) {
            $this->assertContains($k, $personal);
        }
        $this->assertSame(11, count($personal));
        $this->assertSame(4, DB::table('admission_form_fields')->where('admission_step_definition_id', $documents)->count());

        // An admin's own questions are left exactly as they are.
        $this->assertSame(['guardian'], DB::table('admission_form_fields')->where('admission_step_definition_id', $nextOfKin)->pluck('key')->all());

        // Running it again adds nothing.
        (require database_path('migrations/2026_11_19_000001_restore_standard_admission_form_questions.php'))->up();
        $this->assertSame(11, DB::table('admission_form_fields')->where('admission_step_definition_id', $legacy)->count());
    }

    public function test_an_instance_reset_gives_the_default_form_its_questions_back(): void
    {
        $defaultFormSteps = DB::table('admission_step_definitions')->where('group', 'FORM')
            ->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id')->pluck('id');
        DB::table('admission_form_fields')->whereIn('admission_step_definition_id', $defaultFormSteps)->delete();

        (new InstanceDefaultsSeeder())->run(['admission_step_definitions', 'admission_form_fields']);

        $personal = DB::table('admission_step_definitions')->where('group', 'FORM')->where('step_key', 'PERSONAL_INFO')
            ->whereNull('program_category')->whereNull('program_id')->whereNull('major_program_id')->first();
        $this->assertNotNull($personal);
        $this->assertSame('User', $personal->icon);
        $this->assertContains('nationality', DB::table('admission_form_fields')->where('admission_step_definition_id', $personal->id)->pluck('system_key')->all());
        $this->assertFalse(DB::table('admission_step_definitions')->where('group', 'FORM')->where('step_key', 'personal_information')
            ->whereNull('major_program_id')->where('is_active', true)->exists(), 'No second, lowercase Personal Information step.');
    }
}
