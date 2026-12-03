<?php

namespace Tests\Unit\StructureDeletion;

use App\Modules\StructureDeletion\Exceptions\StructureDeletionException;
use App\Modules\StructureDeletion\ImpactToken;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Boots the app for Crypt only — no database. */
class ImpactTokenTest extends TestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_round_trip_returns_the_counts(): void
    {
        $counts = ['reassign:students.program_id' => 3, 'removed:program_courses.program_id' => 2];
        $t = ImpactToken::issue('program', 12, 7, $counts);

        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $t['expiresAt']);
        $this->assertSame(['reassign:students.program_id' => 3, 'removed:program_courses.program_id' => 2], ImpactToken::verify($t['impactId'], 'program', 12, 7));
    }

    public function test_another_subject_user_expiry_or_garbage_is_impact_expired(): void
    {
        $t = ImpactToken::issue('program', 12, 7, [])['impactId'];

        foreach ([
            fn () => ImpactToken::verify($t, 'program', 13, 7),
            fn () => ImpactToken::verify($t, 'faculty', 12, 7),
            fn () => ImpactToken::verify($t, 'program', 12, 8),
            fn () => ImpactToken::verify('not-a-token', 'program', 12, 7),
            function () use ($t) {
                Carbon::setTestNow(Carbon::now()->addMinutes(ImpactToken::TTL_MINUTES + 1));
                ImpactToken::verify($t, 'program', 12, 7);
            },
        ] as $i => $call) {
            try {
                $call();
                $this->fail("case $i should have been refused");
            } catch (StructureDeletionException $e) {
                $this->assertSame('IMPACT_EXPIRED', $e->errorCode, "case $i");
                $this->assertSame(409, $e->getStatusCode());
            }
        }
    }

    public function test_changed_keys_names_count_and_bucket_differences(): void
    {
        $this->assertSame([], ImpactToken::changedKeys(['reassign:a' => 1], ['reassign:a' => 1]));
        $this->assertSame(['a', 'b', 'c'], ImpactToken::changedKeys(
            ['reassign:a' => 1, 'removed:b' => 2, 'removed:c' => 1],
            ['reassign:a' => 2, 'reassign:b' => 2],
        ));
    }
}
