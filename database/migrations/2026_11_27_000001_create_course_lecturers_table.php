<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Lecturers are assigned to courses (2026-11-27), not to one session's
 * offering. A course lecturer teaches every offering of the course in a
 * session that hasn't ended, until an admin removes them; offerings in
 * ended sessions keep the lecturers who actually taught them.
 *
 * Backfill: every lecturer on an offering in a session that hasn't ended
 * becomes a course lecturer (a "primary" role wins over others), then each
 * such offering gets the course's lecturers it was missing. Local rows only:
 * those offerings share one Moodle course, where the lecturer is already a
 * teacher; courses:generate-offerings records the Moodle side daily.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('course_lecturers', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_id');
            $table->unsignedInteger('lecturer_id');
            $table->string('role', 20)->default('primary');
            $table->unsignedInteger('assigned_by')->nullable();
            $table->timestamps();

            $table->foreign('course_id')->references('id')->on('courses')->cascadeOnDelete();
            $table->foreign('lecturer_id')->references('id')->on('lecturers')->cascadeOnDelete();
            $table->unique(['course_id', 'lecturer_id']);
            $table->index('lecturer_id');
        });

        $today = now()->startOfDay();
        $live = DB::table('course_offering_lecturers as ol')
            ->join('course_offerings as o', 'o.id', '=', 'ol.offering_id')
            ->join('academic_sessions as s', 's.id', '=', 'o.academic_session_id')
            ->where('s.end_date', '>=', $today)
            ->orderByRaw("ol.role = 'primary' desc")->orderBy('ol.id')
            ->get(['o.course_id', 'ol.lecturer_id', 'ol.role']);

        $now = now();
        foreach ($live as $row) {
            DB::table('course_lecturers')->insertOrIgnore([
                'course_id' => $row->course_id,
                'lecturer_id' => $row->lecturer_id,
                'role' => $row->role ?: 'primary',
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // Each live offering gets the course lecturers it is missing.
        $missing = DB::table('course_lecturers as cl')
            ->join('course_offerings as o', 'o.course_id', '=', 'cl.course_id')
            ->join('academic_sessions as s', 's.id', '=', 'o.academic_session_id')
            ->where('s.end_date', '>=', $today)
            ->whereNotExists(fn ($q) => $q->from('course_offering_lecturers as x')
                ->whereColumn('x.offering_id', 'o.id')->whereColumn('x.lecturer_id', 'cl.lecturer_id'))
            ->get(['o.id as offering_id', 'cl.lecturer_id', 'cl.role']);
        foreach ($missing as $row) {
            DB::table('course_offering_lecturers')->insertOrIgnore([
                'offering_id' => $row->offering_id,
                'lecturer_id' => $row->lecturer_id,
                'role' => $row->role,
                'created_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('course_lecturers');
    }
};
