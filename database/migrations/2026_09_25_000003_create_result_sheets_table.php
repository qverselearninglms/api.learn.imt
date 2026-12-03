<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * C5 result_sheets — one per course offering, the unit of the
 * DRAFT -> SUBMITTED -> APPROVED -> PUBLISHED workflow. Backfilled for
 * every offering that already has grades, using the LOWEST status among
 * its grades (a half-published legacy offering is not "published").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('result_sheets', function (Blueprint $table) {
            $table->increments('id');
            $table->unsignedInteger('course_offering_id')->unique();
            $table->enum('status', ['DRAFT', 'SUBMITTED', 'APPROVED', 'PUBLISHED'])->default('DRAFT');
            $table->dateTime('last_pulled_at')->nullable();
            $table->unsignedInteger('last_pull_job_id')->nullable();
            $table->unsignedInteger('unmapped_item_count')->default(0);
            $table->unsignedInteger('submitted_by')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->unsignedInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->dateTime('published_at')->nullable();
            $table->string('remarks', 500)->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->dateTime('updated_at')->useCurrent()->useCurrentOnUpdate();

            $table->foreign('course_offering_id')->references('id')->on('course_offerings')->cascadeOnDelete();
            $table->foreign('submitted_by')->references('id')->on('users')->nullOnDelete();
            $table->foreign('approved_by')->references('id')->on('users')->nullOnDelete();
            $table->index('status');
        });

        $rank = ['DRAFT' => 0, 'SUBMITTED' => 1, 'APPROVED' => 2, 'PUBLISHED' => 3];

        DB::table('grades')
            ->join('course_offerings', function ($join) {
                $join->on('course_offerings.course_id', '=', 'grades.course_id')
                    ->on('course_offerings.semester_id', '=', 'grades.semester_id');
            })
            ->select('course_offerings.id as offering_id', 'grades.status')
            ->orderBy('grades.id')
            ->get()
            ->groupBy('offering_id')
            ->each(function ($rows, $offeringId) use ($rank) {
                $lowest = $rows->pluck('status')->sortBy(fn ($s) => $rank[$s])->first();
                DB::table('result_sheets')->insertOrIgnore([
                    'course_offering_id' => $offeringId,
                    'status' => $lowest,
                    'published_at' => $lowest === 'PUBLISHED' ? now() : null,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('result_sheets');
    }
};
