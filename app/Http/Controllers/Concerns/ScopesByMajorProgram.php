<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Major-Program Scoping enforcement — BACKEND_WORK_STILL_NEEDED
 * (2026-09-14) A4. The grant mechanism (role assignment, user creation,
 * /auth/me) was already live; this is the missing other half — actually
 * narrowing what a scoped caller can see. Shared across every entity that
 * traces back to a Program (applications, students, invoices, course
 * offerings) so the same rules — narrowing param, OUT_OF_SCOPE, the
 * empty-scope-means-empty-list guarantee — can't drift between them.
 */
trait ScopesByMajorProgram
{
    /**
     * Narrows $query to the caller's major-program scope via $relationPath
     * (a whereHas-style dot-notation relation chain ending on the model
     * that carries major_program_id — e.g. 'program', 'student.program',
     * 'course.programCourses.program'). An unrestricted caller ('ALL', or
     * a user with zero scoped role grants — see
     * User::majorProgramScope()'s docblock) passes through untouched
     * unless the caller supplied ?majorProgramId=, which then also
     * narrows an unrestricted caller (it's a display filter for them, not
     * just an enforcement mechanism). A scoped caller with zero
     * MajorProgram rows left (every one they were granted has since been
     * deleted) gets a guaranteed-empty result — never falls through to
     * unfiltered.
     */
    private function applyMajorProgramScope(Builder $query, User $user, string $relationPath, Request $request): Builder
    {
        $scope = $user->majorProgramScope();
        $requestedId = $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null;

        if ($scope === 'ALL') {
            if ($requestedId !== null) {
                $query->whereHas($relationPath, fn($q) => $q->where('major_program_id', $requestedId));
            }

            return $query;
        }

        $scopedIds = collect($scope)->pluck('id')->all();

        if ($requestedId !== null) {
            $this->denyUnless(in_array($requestedId, $scopedIds, true), 'OUT_OF_SCOPE: majorProgramId ' . $requestedId . ' is not within your assigned scope.', $requestedId, $scopedIds);
            $scopedIds = [$requestedId];
        }

        if ($scopedIds === []) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereHas($relationPath, fn($q) => $q->whereIn('major_program_id', $scopedIds));
    }

    /**
     * Same resolution as applyMajorProgramScope() (including the
     * OUT_OF_SCOPE abort on an out-of-scope ?majorProgramId=), but for a
     * service that owns its own query builder and just wants the id list
     * to filter by — not this trait's whereHas call directly. Returns
     * null for "don't filter" (unrestricted caller, no narrowing param),
     * or a list of MajorProgram ids to filter to (possibly [], meaning
     * "return nothing" — the caller must treat [] as a real filter, not
     * skip it).
     *
     * @return list<int>|null
     */
    private function resolveMajorProgramScopeIds(User $user, Request $request): ?array
    {
        $scope = $user->majorProgramScope();
        $requestedId = $request->filled('majorProgramId') ? $request->integer('majorProgramId') : null;

        if ($scope === 'ALL') {
            return $requestedId !== null ? [$requestedId] : null;
        }

        $scopedIds = collect($scope)->pluck('id')->all();

        if ($requestedId !== null) {
            $this->denyUnless(in_array($requestedId, $scopedIds, true), 'OUT_OF_SCOPE: majorProgramId ' . $requestedId . ' is not within your assigned scope.', $requestedId, $scopedIds);

            return [$requestedId];
        }

        return $scopedIds;
    }

    /**
     * For a single-record GET: 403s OUT_OF_SCOPE if $majorProgramId (the
     * record's own, resolved by the caller) isn't in the caller's scope.
     * No-op for an unrestricted caller. $majorProgramId null (the record's
     * program has no MajorProgram set at all) is treated as in-scope for
     * everyone — scoping can't restrict access to something that was
     * never assigned a major program to begin with.
     */
    private function assertMajorProgramInScope(User $user, ?int $majorProgramId): void
    {
        $scope = $user->majorProgramScope();
        if ($scope === 'ALL' || $majorProgramId === null) {
            return;
        }

        $scopedIds = collect($scope)->pluck('id')->all();

        $this->denyUnless(in_array($majorProgramId, $scopedIds, true), 'OUT_OF_SCOPE: This record is not within your assigned scope.', $majorProgramId, $scopedIds);
    }

    /**
     * Same as assertMajorProgramInScope(), for a record that can map to
     * MORE than one MajorProgram (e.g. a CourseOffering via its course's
     * many-to-many ProgramCourse rows) — in scope if ANY of them is.
     * $majorProgramIds with no non-null entries at all (nothing mapped to
     * a major program) is treated as in-scope for everyone, same
     * reasoning as the single-id version.
     *
     * @param list<int|null> $majorProgramIds
     */
    private function assertAnyMajorProgramInScope(User $user, array $majorProgramIds): void
    {
        $scope = $user->majorProgramScope();
        $ids = array_values(array_unique(array_filter($majorProgramIds, fn ($id) => $id !== null)));

        if ($scope === 'ALL' || $ids === []) {
            return;
        }

        $scopedIds = collect($scope)->pluck('id')->all();

        $this->denyUnless(array_intersect($ids, $scopedIds) !== [], 'OUT_OF_SCOPE: This record is not within your assigned scope.', $ids[0] ?? null, $scopedIds);
    }

    /**
     * Throws the structured OUT_OF_SCOPE 403 (B11) unless $allowed.
     *
     * @param list<int|string> $callerScope
     */
    private function denyUnless(bool $allowed, string $message, ?int $requestedMajorProgramId, array $callerScope): void
    {
        if (! $allowed) {
            throw new \App\Exceptions\OutOfScopeException($message, $requestedMajorProgramId, array_map('intval', $callerScope));
        }
    }
}
