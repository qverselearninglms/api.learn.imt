<?php

namespace App\Models\Admission;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AdmissionFormField extends ApiModel
{
    protected $table = 'admission_form_fields';

    protected $casts = [
        'is_required' => 'boolean',
        'repeatable' => 'boolean',
        'options' => 'array',
        'validation' => 'array',
        'is_active' => 'boolean',
        'locked_required' => 'boolean',
        'default_value' => 'array',
        'visible_when' => 'array',
    ];

    public function step(): BelongsTo
    {
        return $this->belongsTo(AdmissionStepDefinition::class, 'admission_step_definition_id');
    }

    /** Dynamic Admission, README §2A — one level of nesting for REPEATING_GROUP. */
    public function parentField(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_field_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_field_id')->orderBy('order');
    }
}
