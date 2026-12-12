<?php

namespace App\Conversation\Message;

final readonly class RunTurn
{
    public function __construct(
        public int $epoch,
        public int $tick,
    ) {
    }
}
