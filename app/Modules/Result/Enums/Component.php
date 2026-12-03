<?php

namespace App\Modules\Result\Enums;

enum Component: string
{
    case CA = 'CA';
    case EXAM = 'EXAM';

    public function rawColumn(): string
    {
        return $this === self::CA ? 'raw_ca_score' : 'raw_exam_score';
    }

    public function effectiveColumn(): string
    {
        return $this === self::CA ? 'ca_score' : 'exam_score';
    }

    public function missingFlag(): RowFlag
    {
        return $this === self::CA ? RowFlag::MISSING_CA : RowFlag::MISSING_EXAM;
    }
}
