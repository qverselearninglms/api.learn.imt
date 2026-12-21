<?php

namespace App\Modules\AI\Services;

/** Validates generated quiz data again before storing any draft question (2026-12-07). */
final class QuizQuestionValidator
{
    public function validate(array $items, array $sourceDocumentIds, array $existingStems = []): array
    {
        $valid = []; $invalid = []; $seen = array_fill_keys(array_map(fn ($s) => mb_strtolower(trim((string) $s)), $existingStems), true);
        foreach ($items as $item) {
            $reason = $this->reason($item, $sourceDocumentIds, $seen);
            if ($reason !== null) { $invalid[] = ['question' => $item, 'reason' => $reason]; continue; }
            $seen[mb_strtolower(trim($item['stem']))] = true;
            $valid[] = $item;
        }
        return ['valid' => $valid, 'invalid' => $invalid];
    }

    private function reason(mixed $item, array $sourceDocumentIds, array $seen): ?string
    {
        if (!is_array($item)) return 'Question is not an object.';
        foreach (['type', 'stem', 'options', 'answer', 'explanation', 'difficulty', 'bloom_level', 'source'] as $field) if (!array_key_exists($field, $item)) return "Missing {$field}.";
        if (!in_array($item['type'], ['MCQ', 'TRUE_FALSE', 'SHORT_ANSWER'], true)) return 'Unsupported question type.';
        if (!is_string($item['stem']) || trim($item['stem']) === '') return 'Question stem is empty.';
        if (isset($seen[mb_strtolower(trim($item['stem']))])) return 'Duplicate question stem.';
        if (!in_array($item['difficulty'], ['EASY', 'MEDIUM', 'HARD'], true)) return 'Invalid difficulty.';
        if (!in_array($item['bloom_level'], ['REMEMBER', 'UNDERSTAND', 'APPLY', 'ANALYSE'], true)) return 'Invalid Bloom level.';
        if (!is_array($item['source']) || !isset($item['source']['document_id'], $item['source']['pages']) || !in_array((int) $item['source']['document_id'], $sourceDocumentIds, true) || !is_string($item['source']['pages']) || !preg_match('/^\\d+(?:-\\d+)?$/', $item['source']['pages'])) return 'Source reference is missing or outside the selected materials.';
        if (!is_array($item['options']) || !is_string($item['answer']) || !is_string($item['explanation'])) return 'Options, answer, or explanation has the wrong type.';
        if ($item['type'] === 'MCQ') {
            $options = array_map(fn ($option) => mb_strtolower(trim((string) $option)), $item['options']);
            if (count($options) !== 4 || count(array_unique($options)) !== 4) return 'Multiple-choice questions require four distinct options.';
            foreach ($options as $option) if (str_contains($option, 'all of the above') || str_contains($option, 'none of the above')) return 'All/none-of-the-above options are not allowed.';
            if (!in_array(mb_strtolower(trim($item['answer'])), $options, true)) return 'The answer must match one option.';
        } elseif ($item['type'] === 'TRUE_FALSE') {
            if (array_map(fn ($value) => mb_strtolower(trim((string) $value)), $item['options']) !== ['true', 'false']) return 'True/False questions must have exactly True and False options.';
            if (!in_array(mb_strtolower(trim($item['answer'])), ['true', 'false'], true)) return 'True/False answer must be True or False.';
        } elseif ($item['options'] !== []) return 'Short-answer questions must have no options.';
        return null;
    }
}
