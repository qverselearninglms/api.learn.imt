<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contract v1.1 (A46): tutors set assessment weights in the Moodle gradebook and the
 * portal uses them. Per-item effective weight is stored on the mapping; the derived
 * CA / exam percentage split lives on the sheet. Scheme weights become the fallback.
 * Also detaches gradebook.manage from tutor/hod (C6) that a reseed had re-attached (B13.2).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('moodle_grade_item_mappings', function (Blueprint $table) {
            $table->decimal('moodle_weight', 9, 6)->nullable()->after('grade_max');
        });
        Schema::table('result_sheets', function (Blueprint $table) {
            $table->decimal('moodle_ca_weight', 5, 2)->nullable()->after('unmapped_item_count');
            $table->decimal('moodle_exam_weight', 5, 2)->nullable()->after('moodle_ca_weight');
        });

        $permissionId = DB::table('permissions')->where('name', 'gradebook.manage')->value('id');
        $roleIds = DB::table('roles')->whereIn('name', ['tutor', 'hod'])->pluck('id');
        if ($permissionId !== null && $roleIds->isNotEmpty()) {
            DB::table('role_permissions')->where('permission_id', $permissionId)->whereIn('role_id', $roleIds)->delete();
        }
    }

    public function down(): void
    {
        Schema::table('result_sheets', fn (Blueprint $t) => $t->dropColumn(['moodle_ca_weight', 'moodle_exam_weight']));
        Schema::table('moodle_grade_item_mappings', fn (Blueprint $t) => $t->dropColumn('moodle_weight'));
    }
};
