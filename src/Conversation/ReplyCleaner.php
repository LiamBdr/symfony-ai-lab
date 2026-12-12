<?php

namespace App\Conversation;

use Symfony\Component\String\UnicodeString;

use function Symfony\Component\String\u;

final class ReplyCleaner
{
    public const int MAX_LENGTH = 100;

    /**
     * @param list<string> $labels
     */
    public static function clean(string $raw, array $labels = []): string
    {
        $allowance = self::allowance($labels);
        $reply = self::addressed(self::excerpt($raw, self::MAX_LENGTH + $allowance), $labels);
        if ($reply->length() > self::MAX_LENGTH + $allowance) {
            $reply = self::addressed(self::excerpt($raw, self::MAX_LENGTH), $labels);
        }

        return $reply->toString();
    }

    /**
     * @param list<string> $labels
     */
    public static function exceedsMaxLength(string $raw, array $labels = []): bool
    {
        return self::normalized($raw)->length() > self::MAX_LENGTH + self::allowance($labels);
    }

    /**
     * @param list<string> $labels
     */
    private static function allowance(array $labels): int
    {
        return u(self::salutation($labels))->length();
    }

    /**
     * @param list<string> $labels
     */
    private static function salutation(array $labels): string
    {
        return $labels === [] ? '' : implode(', ', $labels).', ';
    }

    private static function excerpt(string $raw, int $limit): UnicodeString
    {
        $text = self::normalized($raw);
        if ($text->length() <= $limit) {
            return $text;
        }

        $excerpt = $text->slice(0, $limit);
        $sentences = $excerpt->match('/^.*[.!?…]/s');
        if ($sentences !== []) {
            return u($sentences[0]);
        }

        return $excerpt->slice(0, $limit - 1)->beforeLast(' ')->trimEnd()->append('…');
    }

    /**
     * @param list<string> $labels
     */
    private static function addressed(UnicodeString $reply, array $labels): UnicodeString
    {
        if ($reply->isEmpty() || $labels === []) {
            return $reply;
        }

        foreach ($labels as $label) {
            $animal = preg_quote(explode(' ', $label)[0], '/');
            if ($reply->match('/(?<!\p{L})'.$animal.'(?!\p{L})/i') !== []) {
                return $reply;
            }
        }

        $firstWord = u($reply->match('/^\p{L}+/')[0] ?? '');
        $keepsCase = \in_array($firstWord->toString(), self::agentNames(), true)
            || ($firstWord->length() > 1 && $firstWord->upper()->equalsTo($firstWord));

        return ($keepsCase ? $reply : $reply->slice(0, 1)->lower()->append($reply->slice(1)->toString()))
            ->prepend(self::salutation($labels));
    }

    private static function normalized(string $raw): UnicodeString
    {
        return u($raw)
            |> self::withoutEmoji(...)
            |> self::withoutWrappingQuotes(...)
            |> self::withoutNamePrefix(...)
            |> self::withoutWrappingQuotes(...);
    }

    private static function withoutEmoji(UnicodeString $text): UnicodeString
    {
        return $text->replaceMatches('/\h*[\p{Extended_Pictographic}\p{Emoji_Modifier}\x{FE0F}\x{200D}]+/', '')->trim();
    }

    private static function withoutWrappingQuotes(UnicodeString $text): UnicodeString
    {
        $matches = $text->match('/^[«"“]\s*(?<inner>[^«»"“”]*?)\s*[»"”]?$/');

        return $matches === [] ? $text : u($matches['inner']);
    }

    private static function withoutNamePrefix(UnicodeString $text): UnicodeString
    {
        $names = implode('|', array_map(static fn (string $name): string => preg_quote($name, '/'), self::agentNames()));

        return $text->trim()->replaceMatches('/^(?:\*\*)?(?:'.$names.')(?:\*\*)?\s*:\s*/', '')->trim();
    }

    /**
     * @return list<string>
     */
    private static function agentNames(): array
    {
        return [Author::Ada->label(), Author::Alan->label()];
    }
}
