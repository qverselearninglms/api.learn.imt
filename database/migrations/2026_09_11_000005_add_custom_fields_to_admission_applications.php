<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-Program Platform §B — holds submitted values for whichever
 * AdmissionFormField defs resolved for this application's program (keyed
 * by AdmissionFormField.key). Nullable, additive — every existing
 * application row is unaffected; only ever populated for a program with
 * its own dynamic FORM fields going forward.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admission_applications', function (Blueprint $table) {
            $table->json('custom_fields')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('admission_applications', function (Blueprint $table) {
            $table->dropColumn('custom_fields');
        });
    }
};
