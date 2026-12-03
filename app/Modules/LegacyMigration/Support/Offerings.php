<?php

namespace App\Modules\LegacyMigration\Support;

use Illuminate\Support\Facades\DB;

/** course_offerings are unique per (course, semester); find or create one. */
final class Offerings
{
    public static function ensure(RunContext $ctx, int $courseId, int $sessionId, int $semesterId, string $status = 'CLOSED'): int
    {
        $key = "$courseId:$semesterId";
        if (($id = $ctx->mapGet('offering', $key, 'offering')) !== null) {
            return $id;
        }
        if ($courseId > 0 && $semesterId > 0) {
            $existing = DB::table('course_offerings')->where('course_id', $courseId)->where('semester_id', $semesterId)->value('id');
            if ($existing !== null) {
                $ctx->mapPut('offering', $key, 'offering', 'course_offerings', (int) $existing);

                return (int) $existing;
            }
        }

        $id = $ctx->insert('course_offerings', [
            'course_id' => $courseId,
            'academic_session_id' => $sessionId,
            'semester_id' => $semesterId,
            'status' => $status,
        ]);
        $ctx->mapPut('offering', $key, 'offering', 'course_offerings', $id);
        $ctx->count('offering', 'created');

        return $id;
    }
}
