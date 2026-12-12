<?php

namespace App\Conversation;

final class ReplyCleaner
{
    public const int MAX_LENGTH = 100;

    public static function clean(string $raw, int $names = 0): string
    {
        $limit = self::MAX_LENGTH + $names;
        $text = self::normalized($raw);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }

        $excerpt = mb_substr($text, 0, $limit);
        if (1 === preg_match('/^.*[.!?…]/su', $excerpt, $sentences)) {
            return $sentences[0];
        }

        $excerpt = mb_substr($excerpt, 0, $limit - 1);
        $lastSpace = mb_strrpos($excerpt, ' ');

        return rtrim(false === $lastSpace ? $excerpt : mb_substr($excerpt, 0, $lastSpace)).'…';
    }

    public static function exceedsMaxLength(string $raw, int $names = 0): bool
    {
        return mb_strlen(self::normalized($raw)) > self::MAX_LENGTH + $names;
    }

    /**
     * @param list<string> $labels
     */
    public static function address(string $reply, array $labels): string
    {
        if ('' === $reply || [] === $labels) {
            return $reply;
        }

        foreach ($labels as $label) {
            $animal = preg_quote(explode(' ', $label)[0], '/');
            if (1 === preg_match('/(?<!\p{L})'.$animal.'(?!\p{L})/iu', $reply)) {
                return $reply;
            }
        }

        $firstWord = 1 === preg_match('/^\p{L}+/u', $reply, $matches) ? $matches[0] : '';
        $keepsCase = \in_array($firstWord, [Author::Ada->label(), Author::Alan->label()], true)
            || (mb_strlen($firstWord) > 1 && mb_strtoupper($firstWord) === $firstWord);

        return implode(', ', $labels).', '.($keepsCase ? $reply : mb_lcfirst($reply));
    }

    private static function normalized(string $raw): string
    {
        return self::withoutWrappingQuotes(self::withoutNamePrefix(self::withoutWrappingQuotes(self::withoutEmoji($raw))));
    }

    private static function withoutEmoji(string $text): string
    {
        return trim((string) preg_replace('/\h*[\p{Extended_Pictographic}\p{Emoji_Modifier}\x{FE0F}\x{200D}]+/u', '', $text));
    }

    private static function withoutWrappingQuotes(string $text): string
    {
        return 1 === preg_match('/^[«"“]\s*(?<inner>[^«»"“”]*?)\s*[»"”]?$/u', $text, $matches) ? $matches['inner'] : $text;
    }

    private static function withoutNamePrefix(string $raw): string
    {
        return trim((string) preg_replace('/^(?:\*\*)?(?:Alan|Ada)(?:\*\*)?\s*:\s*/u', '', trim($raw)));
    }
}
