<?php

namespace App\Modules\LegacyMigration\Support;

use RuntimeException;

/** Thrown between records when a super admin cancels a run. */
class CancelledException extends RuntimeException
{
}
