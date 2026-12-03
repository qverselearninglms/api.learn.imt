<?php

namespace App\Modules\LegacyMigration\Support;

use RuntimeException;

/** A step refused to start (prerequisite missing). Nothing was written. */
class StepBlockedException extends RuntimeException
{
}
