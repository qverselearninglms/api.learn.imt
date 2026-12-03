<?php

namespace App\Models\Academic;

use App\Models\ApiModel;
use App\Models\Auth\UserRole;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Major-Program Scoping, README.md §4.A. Administrative scope (who
 * manages it, which calendar/fee schedule it runs on) — orthogonal to
 * `Program.program_category` (structural shape).
 */
class MajorProgram extends ApiModel
{
    protected $table = 'major_programs';

    protected $casts = [
        'is_active' => 'boolean',
        'structure_profile' => 'array',
        'moodle_root_category_id' => 'integer',
    ];

    public function programs(): HasMany
    {
        return $this->hasMany(Program::class);
    }

    public function academicSessions(): HasMany
    {
        return $this->hasMany(AcademicSession::class);
    }

    public function userRoles(): HasMany
    {
        return $this->hasMany(UserRole::class);
    }

    /** B25/brief item 9 — Certificate/Foundational-style: offerings tie to a session, never a semester. */
    public function isSessionOnly(): bool
    {
        return $this->term_structure === 'SESSION';
    }
}
