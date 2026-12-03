<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use App\Models\MoodleSync\MoodleSyncCategory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * Multi-Structure Portal restructure, README.md §3. Generic self-referential
 * tree node — either a "mirror node" for a real Faculty/Department/
 * Program/Level/Semester row (exactly one of the *_id backing FKs below is
 * set) or a "pure structural node" with none of them set (e.g. a
 * secondary school's Stream/Section, which has no dedicated table).
 */
class AcademicUnit extends ApiModel
{
    protected $table = 'academic_units';

    protected $casts = [
        'metadata' => 'array',
        'is_active' => 'boolean',
        'term_number' => 'integer',
    ];

    public function type(): BelongsTo
    {
        return $this->belongsTo(AcademicUnitType::class, 'type_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function faculty(): BelongsTo
    {
        return $this->belongsTo(Faculty::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    public function level(): BelongsTo
    {
        return $this->belongsTo(Level::class);
    }

    public function semester(): BelongsTo
    {
        return $this->belongsTo(Semester::class);
    }

    public function majorProgram(): BelongsTo
    {
        return $this->belongsTo(MajorProgram::class);
    }

    public function moodleSyncCategory(): HasOne
    {
        return $this->hasOne(MoodleSyncCategory::class, 'academic_unit_id');
    }

    /**
     * The real entity a mirror node points at, or null for a pure
     * structural node — used by controllers/services instead of each
     * checking all six backing FKs individually.
     */
    public function linkedEntity(): Faculty|Department|Program|Level|Semester|MajorProgram|null
    {
        return $this->faculty ?? $this->department ?? $this->program ?? $this->level ?? $this->semester ?? $this->majorProgram;
    }
}
