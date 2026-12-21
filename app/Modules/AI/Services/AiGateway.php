<?php

namespace App\Modules\AI\Services;

interface AiGateway
{
    public function run(AiCall $call): AiResult;

    /** Stream each text delta as it arrives, then return the logged final result. */
    public function stream(AiCall $call, callable $onText): AiResult;
}
