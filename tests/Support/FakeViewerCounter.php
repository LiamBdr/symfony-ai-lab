<?php

namespace App\Tests\Support;

use App\Conversation\Presence\PresenceUnavailableException;
use App\Conversation\Presence\ViewerCounter;

final readonly class FakeViewerCounter implements ViewerCounter
{
    public function __construct(
        private int|PresenceUnavailableException $result,
    ) {
    }

    public function count(): int
    {
        if ($this->result instanceof PresenceUnavailableException) {
            throw $this->result;
        }

        return $this->result;
    }
}
