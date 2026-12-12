<?php

namespace App\Tests\Support;

use App\Conversation\Generation\ReplyStream;
use Symfony\Component\Clock\MockClock;

final class FakeReplyStream implements ReplyStream
{
    public bool $cancelled = false;

    /**
     * @param list<string> $chunks
     */
    public function __construct(
        private readonly MockClock $clock,
        private readonly array $chunks,
        private readonly float $secondsPerChunk,
    ) {
    }

    public function chunks(): iterable
    {
        foreach ($this->chunks as $chunk) {
            if ($this->cancelled) {
                return;
            }

            $this->clock->sleep($this->secondsPerChunk);

            yield $chunk;
        }
    }

    public function cancel(): void
    {
        $this->cancelled = true;
    }
}
