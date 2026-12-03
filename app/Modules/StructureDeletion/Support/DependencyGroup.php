<?php

namespace App\Modules\StructureDeletion\Support;

use Closure;
use Illuminate\Database\Query\Builder;

/**
 * One group of dependent rows in a delete impact (API_CONTRACT.md
 * "removed" / "unlinked" / "reassign"). `query` returns a fresh builder over
 * exactly the affected rows of `table`; the executor applies:
 *   removed  -> delete (nothing at all when `noop`: the value disappears with the subject row)
 *   unlinked -> `column` = NULL
 *   reassign -> `column` = target id, or, when optional and no target is given,
 *               `fallbackValue` (NULL = unlink; e.g. the subject's parent for child units)
 */
final class DependencyGroup
{
    public const REMOVED = 'removed';
    public const UNLINKED = 'unlinked';
    public const REASSIGN = 'reassign';

    /** @param Closure(): Builder $query */
    public function __construct(
        public readonly string $bucket,
        public readonly string $key,
        public readonly string $label,
        public readonly ?string $detail,
        public readonly string $table,
        public readonly string $column,
        public readonly Closure $query,
        public readonly bool $required = false,
        public readonly ?string $targetType = null,
        public readonly ?int $fallbackValue = null,
        public readonly ?string $fallbackLabel = null,
        public readonly bool $noop = false,
    ) {
    }

    public function query(): Builder
    {
        return ($this->query)();
    }

    /** "bucket:key" — what the impact token fingerprints. */
    public function fingerprintKey(): string
    {
        return $this->bucket . ':' . $this->key;
    }
}
