<?php

namespace App\Conversation;

enum Author: string
{
    case Alan = 'alan';
    case Ada = 'ada';
    case Visitor = 'visitor';

    public function isAgent(): bool
    {
        return self::Visitor !== $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::Alan => 'Alan',
            self::Ada => 'Ada',
            self::Visitor => 'Visiteur',
        };
    }

    public function partner(): self
    {
        return match ($this) {
            self::Alan => self::Ada,
            self::Ada => self::Alan,
            self::Visitor => throw new \LogicException('A visitor has no conversation partner.'),
        };
    }
}
