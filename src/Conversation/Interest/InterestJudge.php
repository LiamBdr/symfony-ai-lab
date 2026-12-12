<?php

namespace App\Conversation\Interest;

interface InterestJudge
{
    public function judge(string $message): int;
}
