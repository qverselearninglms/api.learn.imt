<?php

namespace App\Modules\StructureDeletion\Support;

/** The record a smart delete is about, as resolved by SubjectResolver. */
final class Subject
{
    /**
     * @param array<string, mixed> $row        the subject's own row (audit snapshot)
     * @param list<int>            $mirrorIds  academic_units rows that mirror this record
     * @param array<string, mixed> $facts      data-dependent inputs the catalogue needs
     *                                         (parentId, programId, descendantIds, stepsHaveProgress)
     */
    public function __construct(
        public readonly string $type,
        public readonly int $id,
        public readonly string $table,
        public readonly string $name,
        public readonly ?string $code,
        public readonly array $row = [],
        public readonly array $mirrorIds = [],
        public readonly ?string $blockedReason = null,
        public readonly array $facts = [],
    ) {
    }

    public function fact(string $key, mixed $default = null): mixed
    {
        return $this->facts[$key] ?? $default;
    }
}
