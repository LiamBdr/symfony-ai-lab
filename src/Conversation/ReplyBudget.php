<?php

namespace App\Conversation;

use Random\Randomizer;

final class ReplyBudget
{
    public function __construct(
        private readonly Randomizer $randomizer = new Randomizer(),
    ) {
    }

    public function opening(): int
    {
        return $this->randomizer->getInt(3, 5);
    }

    public function forInterest(int $interest): int
    {
        return match ($interest) {
            1 => 1,
            2 => $this->randomizer->getInt(2, 3),
            default => $this->randomizer->getInt(4, 5),
        };
    }

    public function fallback(): int
    {
        return $this->randomizer->getInt(1, 4);
    }
}
