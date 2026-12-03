<?php

namespace App\Models\Admission;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdmissionSequenceRuleSetting extends ApiModel
{
    protected $table = 'admission_sequence_rule_settings';

    protected $casts = [
        'enabled' => 'boolean',
    ];

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
