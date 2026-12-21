<?php

namespace App\Modules\AI\Services;

interface SpeechToText
{
    /** @return list<array{start:float,end:float,text:string}> */
    public function transcribe(string $audioPath, string $workDir): array;
}
