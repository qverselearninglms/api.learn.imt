<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AcademicUnitType extends ApiModel
{
    protected $table = 'academic_unit_types';

    public function units(): HasMany
    {
        return $this->hasMany(AcademicUnit::class, 'type_id');
    }
}
