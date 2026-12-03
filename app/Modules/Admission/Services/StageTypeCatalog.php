<?php

namespace App\Modules\Admission\Services;

/**
 * Dynamic Admission, README §2B / API_CONTRACTS.md §1.2. The 7 fixed
 * stage types — new *kinds* of behaviour are a code change on both
 * sides, but any *instance* (add/remove/reorder/reword/rescope) is data.
 */
class StageTypeCatalog
{
    public const TYPES = ['MAJOR_PROGRAM_CHOICE', 'PROGRAM_CHOICE', 'PAYMENT', 'FORM', 'DECISION', 'CONTENT', 'DOCUMENT_UPLOAD', 'COMPLETE'];

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        return [
            [
                // A16, added 2026-09-15 — narrows to a major program (e.g.
                // Degree vs. Certificate vs. Part-Time) BEFORE PROGRAM_CHOICE
                // picks a specific program under it. No config: the picker
                // just lists active MajorProgram rows.
                'type' => 'MAJOR_PROGRAM_CHOICE', 'label' => 'Major Program Choice', 'multiple' => false,
                'configFields' => [],
            ],
            [
                'type' => 'PROGRAM_CHOICE', 'label' => 'Program Choice', 'multiple' => false,
                'configFields' => [
                    ['key' => 'collectEntryMode', 'type' => 'BOOLEAN', 'required' => false],
                    ['key' => 'collectStudyMode', 'type' => 'BOOLEAN', 'required' => false],
                    ['key' => 'collectStartTerm', 'type' => 'BOOLEAN', 'required' => false],
                ],
            ],
            [
                'type' => 'PAYMENT', 'label' => 'Payment', 'multiple' => true,
                'configFields' => [
                    ['key' => 'feeCategory', 'type' => 'SELECT', 'required' => true, 'options' => ['APPLICATION', 'ACCEPTANCE', 'TUITION', 'HOSTEL', 'CLEARANCE', 'OTHER']],
                    ['key' => 'feeTypeId', 'type' => 'NUMBER', 'required' => false],
                    ['key' => 'allowInstallments', 'type' => 'BOOLEAN', 'required' => false],
                    ['key' => 'minimumPercent', 'type' => 'NUMBER', 'required' => false, 'min' => 1, 'max' => 100],
                ],
            ],
            ['type' => 'FORM', 'label' => 'Application form', 'multiple' => false, 'configFields' => []],
            [
                'type' => 'DECISION', 'label' => 'Admission Decision', 'multiple' => false,
                'configFields' => [['key' => 'showOfferExpiry', 'type' => 'BOOLEAN', 'required' => false]],
            ],
            [
                'type' => 'CONTENT', 'label' => 'Content / Notice', 'multiple' => true,
                'configFields' => [
                    ['key' => 'title', 'type' => 'TEXT', 'required' => true],
                    ['key' => 'body', 'type' => 'TEXTAREA', 'required' => true],
                    ['key' => 'requireAcknowledgement', 'type' => 'BOOLEAN', 'required' => false],
                    ['key' => 'acknowledgementLabel', 'type' => 'TEXT', 'required' => false],
                ],
            ],
            [
                'type' => 'DOCUMENT_UPLOAD', 'label' => 'Document Upload', 'multiple' => true,
                'configFields' => [['key' => 'documents', 'type' => 'ARRAY', 'required' => true]],
            ],
            [
                'type' => 'COMPLETE', 'label' => 'Complete', 'multiple' => false,
                'configFields' => [
                    ['key' => 'message', 'type' => 'TEXT', 'required' => true],
                    ['key' => 'ctaLabel', 'type' => 'TEXT', 'required' => false],
                    ['key' => 'ctaHref', 'type' => 'TEXT', 'required' => false],
                ],
            ],
        ];
    }

    public static function find(string $type): ?array
    {
        return collect(self::all())->firstWhere('type', $type);
    }

    /**
     * API_CONTRACTS.md §2.2 — validates $config against $type's own
     * configFields. Returns a list of error strings (empty = valid); the
     * caller wraps these into 422 INVALID_STAGE_CONFIG.
     *
     * @return list<string>
     */
    public static function validateConfig(string $type, array $config): array
    {
        $definition = self::find($type);
        if ($definition === null) {
            return ["Unknown stage type '{$type}'."];
        }

        $errors = [];

        foreach ($definition['configFields'] as $field) {
            $key = $field['key'];
            $value = $config[$key] ?? null;

            if ($field['required'] && ($value === null || $value === '')) {
                $errors[] = "config.{$key} is required for stage type {$type}.";

                continue;
            }
            if ($value === null) {
                continue;
            }

            match ($field['type']) {
                'BOOLEAN' => is_bool($value) ?: $errors[] = "config.{$key} must be a boolean.",
                'NUMBER' => is_numeric($value) ?: $errors[] = "config.{$key} must be a number.",
                'TEXT', 'TEXTAREA' => is_string($value) ?: $errors[] = "config.{$key} must be a string.",
                'ARRAY' => is_array($value) ?: $errors[] = "config.{$key} must be an array.",
                'SELECT' => in_array($value, $field['options'] ?? [], true) ?: $errors[] = "config.{$key} must be one of: " . implode(', ', $field['options'] ?? []) . '.',
                default => null,
            };

            if ($field['type'] === 'NUMBER' && is_numeric($value)) {
                if (isset($field['min']) && $value < $field['min']) {
                    $errors[] = "config.{$key} must be at least {$field['min']}.";
                }
                if (isset($field['max']) && $value > $field['max']) {
                    $errors[] = "config.{$key} must be at most {$field['max']}.";
                }
            }
        }

        // PAYMENT's minimumPercent only makes sense alongside allowInstallments.
        if ($type === 'PAYMENT' && isset($config['minimumPercent']) && empty($config['allowInstallments'])) {
            $errors[] = 'config.minimumPercent requires config.allowInstallments to be true.';
        }

        // DOCUMENT_UPLOAD's `documents` array — validate each entry's own shape.
        if ($type === 'DOCUMENT_UPLOAD' && isset($config['documents']) && is_array($config['documents'])) {
            foreach ($config['documents'] as $i => $doc) {
                if (! is_array($doc) || empty($doc['key']) || empty($doc['label']) || ! in_array($doc['accept'] ?? null, ['IMAGE', 'DOCUMENT', 'ANY'], true)) {
                    $errors[] = "config.documents[{$i}] must have key, label, and accept (IMAGE|DOCUMENT|ANY).";
                }
            }
        }

        return $errors;
    }
}
