<?php

namespace App\Models\MoodleSync;

use App\Models\Academic\AcademicUnit;
use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MoodleSyncCategory extends ApiModel
{
    protected $table = 'moodle_sync_categories';

    protected $casts = [
        'last_sync_at' => 'datetime',
        'needs_mapping' => 'boolean',
        'moodle_visible' => 'boolean',
        'suggestion_confidence' => 'integer',
    ];

    public function academicUnit(): BelongsTo
    {
        return $this->belongsTo(AcademicUnit::class);
    }
}

