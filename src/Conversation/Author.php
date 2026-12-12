<?php

namespace App\Conversation;

enum Author: string
{
    case Alan = 'alan';
    case Ada = 'ada';
    case Visitor = 'visitor';

    public static function addressedIn(string $text): ?self
    {
        if (1 !== preg_match('/(?<!\p{L})('.self::Ada->value.'|'.self::Alan->value.')(?!\p{L})/iu', $text, $match)) {
            return null;
        }

        return self::from(mb_strtolower($match[1]));
    }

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
