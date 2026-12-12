<?php

namespace App\Conversation\Message;

final readonly class ResetConversation
{
    public function __construct(
        public string $requestedBy,
    ) {
    }
}
