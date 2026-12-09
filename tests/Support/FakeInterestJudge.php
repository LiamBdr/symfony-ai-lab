<?php

namespace App\Tests\Support;

use App\Conversation\Interest\InterestJudge;
use App\Conversation\Interest\InterestJudgmentFailedException;

final class FakeInterestJudge implements InterestJudge
{
    /** @var list<string> */
    public array $messages = [];

    public function __construct(
        private readonly int|InterestJudgmentFailedException $answer = 2,
    ) {
    }

    public function judge(string $message): int
    {
        $this->messages[] = $message;

        if ($this->answer instanceof InterestJudgmentFailedException) {
            throw $this->answer;
        }

        return $this->answer;
    }
}
