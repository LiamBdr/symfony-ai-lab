<?php

namespace App\Conversation\Message;

use App\Conversation\ConversationEntry;

final readonly class PostVisitorMessage
{
    public function __construct(
        public int $epoch,
        public ConversationEntry $entry,
    ) {
    }
}
