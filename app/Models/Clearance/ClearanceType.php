<?php

namespace App\Models\Clearance;

use App\Models\ApiModel;

class ClearanceType extends ApiModel
{
    protected $table = 'clearance_types';

    protected $casts = [
        'is_active' => 'boolean',
    ];
}
