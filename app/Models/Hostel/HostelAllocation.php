<?php

namespace App\Models\Hostel;

use App\Models\ApiModel;
use App\Models\User\Student;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HostelAllocation extends ApiModel
{
    protected $table = 'hostel_allocations';

    protected $casts = [
        'allocated_at' => 'datetime',
        'vacated_at' => 'datetime',
    ];

    public function student(): BelongsTo
    {
        return $this->belongsTo(Student::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(HostelRoom::class, 'room_id');
    }
}
