<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Level extends ApiModel
{
    protected $table = 'levels';

    /**
     * Plural/hasMany, unlike Faculty/Department/Program/Semester — a
     * single Level (e.g. "100 Level") can legitimately be mirrored under
     * multiple Program branches in the tree, so this is not unique.
     */
    public function academicUnits(): HasMany
    {
        return $this->hasMany(AcademicUnit::class);
    }
}
