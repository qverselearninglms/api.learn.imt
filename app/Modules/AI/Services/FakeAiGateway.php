<?php

namespace App\Modules\AI\Services;

/** Scriptable gateway for feature tests; never contacts Anthropic or writes usage rows. */
final class FakeAiGateway implements AiGateway
{
    /** @var list<AiResult> */
    private array $results = [];
    /** @var list<AiCall> */
    public array $calls = [];

    public function queue(AiResult $result): void { $this->results[] = $result; }

    public function run(AiCall $call): AiResult
    {
        $this->calls[] = $call;
        return array_shift($this->results) ?? new AiResult('Test response', 'OK');
    }

    public function stream(AiCall $call, callable $onText): AiResult
    {
        $result = $this->run($call);
        if ($result->text !== '') $onText($result->text);
        return $result;
    }
}
