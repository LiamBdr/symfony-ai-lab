<?php

namespace App\Tests\Support;

use App\Conversation\Author;
use App\Conversation\Generation\GenerationFailedException;
use App\Conversation\Generation\ReplyGenerator;
use App\Conversation\Generation\ReplyStream;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\Clock\MockClock;

final class FakeReplyGenerator implements ReplyGenerator
{
    /** @var list<Author> */
    public array $speakers = [];

    /** @var list<FakeReplyStream> */
    public array $streams = [];

    /**
     * @param list<string> $chunks
     */
    public function __construct(
        private readonly MockClock $clock,
        private readonly array $chunks = [],
        private readonly float $secondsPerChunk = 0.25,
        private readonly ?GenerationFailedException $failure = null,
    ) {
    }

    public function generate(Author $speaker, MessageBag $context): ReplyStream
    {
        $this->speakers[] = $speaker;

        if ($this->failure !== null) {
            throw $this->failure;
        }

        return $this->streams[] = new FakeReplyStream($this->clock, $this->chunks, $this->secondsPerChunk);
    }
}
