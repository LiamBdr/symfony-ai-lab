<?php

namespace App\Conversation\Generation;

use App\Conversation\Author;
use Symfony\AI\Platform\Message\MessageBag;

interface ReplyGenerator
{
    /**
     * @throws GenerationFailedException
     */
    public function generate(Author $speaker, MessageBag $context): ReplyStream;
}
