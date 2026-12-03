<?php

namespace App\Models\Admission;

use App\Models\Academic\MajorProgram;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdmissionStepDefinition extends ApiModel
{
    protected $table = 'admission_step_definitions';

    protected $casts = [
        'is_required' => 'boolean',
        'is_active' => 'boolean',
        'config' => 'array',
    ];

    public function isRequired(): bool
    {
        return (bool) $this->is_required;
    }

    public function fields(): HasMany
    {
        return $this->hasMany(AdmissionFormField::class, 'admission_step_definition_id')->orderBy('order');
    }

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }
}
