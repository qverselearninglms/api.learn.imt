<?php

namespace Tests\Unit\LegacyMigration;

use App\Modules\LegacyMigration\Support\LegacyApplicationRow;
use PHPUnit\Framework\TestCase;

/** 2026-12-02: a sponsor stands in as next of kin only when it is another person. */
class SponsorAsNextOfKinTest extends TestCase
{
    public function test_a_relative_sponsor_is_next_of_kin(): void
    {
        self::assertTrue(LegacyApplicationRow::sponsorAsNextOfKin('Nkwonta Caroline', 'mother', 'Chinazaekpere', 'Okonkwo'));
        self::assertTrue(LegacyApplicationRow::sponsorAsNextOfKin('Peter Agbo', 'Brother', 'Emmanuel', 'Nnaji'));
    }

    public function test_self_sponsorship_is_not(): void
    {
        self::assertFalse(LegacyApplicationRow::sponsorAsNextOfKin('Peter Agbo', 'self', 'Peter', 'Agbo'));
        self::assertFalse(LegacyApplicationRow::sponsorAsNextOfKin('self sponsor', 'self sponsor', 'Raphael', 'Okwuolisa'));
        self::assertFalse(LegacyApplicationRow::sponsorAsNextOfKin('OKORIE ONYEKACHI SABASTINE', 'Parent', 'SABASTINE', 'OKORIE'));
        self::assertFalse(LegacyApplicationRow::sponsorAsNextOfKin(null, null, 'A', 'B'));
    }

    public function test_an_employer_is_not(): void
    {
        self::assertFalse(LegacyApplicationRow::sponsorAsNextOfKin('Infospeed Telecommunications& Electronics Ltd', 'staff', 'El-Bethel', 'Augustus'));
        self::assertFalse(LegacyApplicationRow::sponsorAsNextOfKin('Samba research  Institute', 'Director', 'Chekwube', 'Eneje'));
    }
}
