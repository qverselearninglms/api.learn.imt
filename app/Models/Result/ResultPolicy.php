<?php

namespace App\Models\Result;

use App\Models\ApiModel;
use App\Models\Academic\MajorProgram;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ResultPolicy extends ApiModel
{
    protected $table = 'result_policies';

    protected $casts = [
        'fee_gate_enabled' => 'boolean',
        'auto_pull_enabled' => 'boolean',
        'adjustment_approval_threshold' => 'decimal:2',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function defaultGradingScheme(): BelongsTo
    {
        return $this->belongsTo(GradingScheme::class, 'default_grading_scheme_id');
    }

    /** One row per major program; created on demand with the seed defaults for programs added after the migration. */
    public static function forMajorProgram(?int $majorProgramId): self
    {
        if ($majorProgramId === null) {
            return new self(['fee_gate_enabled' => false, 'total_rounding' => 'NONE', 'auto_pull_enabled' => false]);
        }

        return self::query()->firstOrCreate(
            ['major_program_id' => $majorProgramId],
            ['fee_gate_enabled' => false, 'total_rounding' => 'NONE', 'auto_pull_enabled' => false]
        );
    }
}
