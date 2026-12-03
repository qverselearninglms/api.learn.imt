<?php

namespace Tests\Unit\LegacyMigration;

use App\Modules\LegacyMigration\Support\LegacyCurrentSession;
use PHPUnit\Framework\TestCase;

class LegacyCurrentSessionTest extends TestCase
{
    public function test_the_row_flagged_active_is_the_current_session(): void
    {
        [$session] = LegacyCurrentSession::pick([
            ['name' => '2024/2025', 'status' => 'inactive'],
            ['name' => '2025/2026', 'status' => 'inactive'],
            ['name' => '2026/2027', 'status' => 'active'],
        ]);

        $this->assertSame('2026/2027', $session);
    }

    public function test_numeric_and_alternative_flag_columns_are_read(): void
    {
        $this->assertSame('2025/2026', LegacyCurrentSession::pick([
            ['name' => '2025-2026', 'status' => 1],
            ['name' => '2026-2027', 'status' => 0],
        ])[0]);
        $this->assertSame('2026/2027', LegacyCurrentSession::pick([
            ['name' => '2025/2026', 'is_current' => '0'],
            ['name' => '2026/2027', 'is_current' => '1'],
        ])[0]);
    }

    public function test_the_newest_session_is_used_when_none_is_flagged(): void
    {
        [$session, $source] = LegacyCurrentSession::pick([
            ['name' => '2025/2026', 'status' => 'inactive'],
            ['name' => '2026/2027', 'status' => 'inactive'],
        ]);

        $this->assertSame('2026/2027', $session);
        $this->assertStringContainsString('none is marked active', $source);
    }

    public function test_no_sessions_means_unknown(): void
    {
        $this->assertNull(LegacyCurrentSession::pick([['name' => 'not a session']])[0]);
    }

    public function test_a_valid_setting_overrides_the_old_database(): void
    {
        $legacy = $this->createMock(\Illuminate\Database\ConnectionInterface::class);
        $legacy->expects($this->never())->method($this->anything());

        [$session, $source] = LegacyCurrentSession::resolve($legacy, '2027-2028');

        $this->assertSame('2027/2028', $session);
        $this->assertStringContainsString('LEGACY_CURRENT_SESSION', $source);
    }

    public function test_a_setting_that_is_not_a_session_is_flagged_not_silently_used(): void
    {
        $this->assertTrue(LegacyCurrentSession::invalidOverride('2027'));
        $this->assertTrue(LegacyCurrentSession::invalidOverride('2025/2027'));
        $this->assertFalse(LegacyCurrentSession::invalidOverride('2026/27'));
        $this->assertFalse(LegacyCurrentSession::invalidOverride(null));
        $this->assertFalse(LegacyCurrentSession::invalidOverride(''));
    }
}
