<?php

namespace App\Modules\AI\Services;

/** What a provider stream has produced so far; kept when the stream fails part-way (2026-12-09). */
final class AiStreamState
{
    public string $text = '';
    public ?string $requestId = null;
    public ?int $ttftMs = null;
    public bool $refused = false;
    /** @var array{input_tokens: int, output_tokens: int, cache_read_tokens: int, cache_write_tokens: int} */
    public array $usage = ['input_tokens' => 0, 'output_tokens' => 0, 'cache_read_tokens' => 0, 'cache_write_tokens' => 0];

    public function __construct(public readonly float $started) {}

    public function delta(string $text, callable $onText): void
    {
        if ($text === '') return;
        $this->ttftMs ??= (int) ((microtime(true) - $this->started) * 1000);
        $this->text .= $text;
        $onText($text);
    }
}
