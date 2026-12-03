<?php

namespace App\Modules\Result\Enums;

/** Mirrors the grades.status DB enum (existing GradeStatus). Order = workflow order. */
enum SheetStatus: string
{
    case DRAFT = 'DRAFT';
    case SUBMITTED = 'SUBMITTED';
    case APPROVED = 'APPROVED';
    case PUBLISHED = 'PUBLISHED';

    public function rank(): int
    {
        return match ($this) {
            self::DRAFT => 0,
            self::SUBMITTED => 1,
            self::APPROVED => 2,
            self::PUBLISHED => 3,
        };
    }
}
