<?php

namespace App\Conversation\Generation;

interface ReplyStream
{
    /**
     * @return iterable<string>
     *
     * @throws GenerationFailedException
     */
    public function chunks(): iterable;

    public function cancel(): void;
}
