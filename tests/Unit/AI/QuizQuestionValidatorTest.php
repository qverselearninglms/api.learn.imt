<?php

namespace Tests\Unit\AI;

use App\Modules\AI\Services\QuizQuestionValidator;
use Tests\TestCase;

class QuizQuestionValidatorTest extends TestCase
{
    public function test_it_rejects_invalid_and_duplicate_mcq_items(): void
    {
        $valid = ['type' => 'MCQ', 'stem' => 'What is a variable?', 'options' => ['A', 'B', 'C', 'D'], 'answer' => 'A', 'explanation' => 'From the notes.', 'difficulty' => 'EASY', 'bloom_level' => 'UNDERSTAND', 'source' => ['document_id' => 4, 'pages' => '2']];
        $bad = $valid; $bad['stem'] = 'What is a constant?'; $bad['answer'] = 'Not listed';
        $validator = new QuizQuestionValidator();

        $result = $validator->validate([$valid, $bad, $valid], [4]);

        $this->assertCount(1, $result['valid']);
        $this->assertCount(2, $result['invalid']);
        $this->assertSame('The answer must match one option.', $result['invalid'][0]['reason']);
        $this->assertSame('Duplicate question stem.', $result['invalid'][1]['reason']);
    }
}
