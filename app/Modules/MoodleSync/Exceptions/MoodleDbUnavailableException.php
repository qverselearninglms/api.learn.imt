<?php

namespace App\Modules\MoodleSync\Exceptions;

use RuntimeException;

/**
 * Moodle's read-only database link (the `moodle` connection) is missing,
 * misconfigured or unreachable. Rendered as a 503 by App\Exceptions\Handler
 * so a pull tells the admin what to fix instead of a bare "Server Error".
 */
class MoodleDbUnavailableException extends RuntimeException
{
}
