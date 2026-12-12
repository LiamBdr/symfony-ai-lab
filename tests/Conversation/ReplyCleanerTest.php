<?php

namespace App\Tests\Conversation;

use App\Conversation\ReplyCleaner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ReplyCleanerTest extends TestCase
{
    #[DataProvider('replies')]
    public function testTheGeneratedTextIsCleaned(string $raw, string $expected): void
    {
        self::assertSame($expected, ReplyCleaner::clean($raw));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function replies(): iterable
    {
        yield 'surrounding spaces' => ["  Bonjour !\n", 'Bonjour !'];
        yield 'name prefix' => ['Alan : Je ne suis pas convaincu.', 'Je ne suis pas convaincu.'];
        yield 'bold name prefix' => ['**Ada** : Quelle idée !', 'Quelle idée !'];
        yield 'prefix without space' => ['Ada:Oui.', 'Oui.'];
        yield 'name only' => ['Ada :', ''];
        yield 'name inside the sentence' => ['Alan a raison sur ce point.', 'Alan a raison sur ce point.'];
        yield 'blank' => ['   ', ''];
        yield 'wrapping guillemets' => ['« Bonjour Alan ! »', 'Bonjour Alan !'];
        yield 'wrapping straight quotes' => ['"Quelle idée !"', 'Quelle idée !'];
        yield 'quoted reply after the name prefix' => ['Ada : « Bonjour ! »', 'Bonjour !'];
        yield 'opening quote never closed' => ['"Hibou rêveur, sache que', 'Hibou rêveur, sache que'];
        yield 'quoted word inside the sentence' => ['Il a dit « oui » trop vite.', 'Il a dit « oui » trop vite.'];
        yield 'quoted word at the start' => ['« Oui » est un mot doux.', '« Oui » est un mot doux.'];
        yield 'emoji at the end' => ['Ils ont des pattes courtes ! 😺', 'Ils ont des pattes courtes !'];
        yield 'emoji sequences inside' => ['Un lapin 🐰✨ peut bondir ! 🤸‍♂️🎢', 'Un lapin peut bondir !'];
        yield 'too long, cut after the last complete sentence' => [
            'Les abeilles dansent pour indiquer les fleurs. Mais rien ne prouve que cette danse soit aussi précise que le racontent les documentaires animaliers.',
            'Les abeilles dansent pour indiquer les fleurs.',
        ];
        yield 'too long without sentence end, cut on a word' => [
            str_repeat('mot ', 40),
            rtrim(str_repeat('mot ', 24)).'…',
        ];
    }

    /**
     * @param list<string> $labels
     */
    #[DataProvider('addressings')]
    public function testTheReplyIsAddressedToTheWaitingVisitors(string $reply, array $labels, string $expected): void
    {
        self::assertSame($expected, ReplyCleaner::clean($reply, $labels));
    }

    /**
     * @return iterable<string, array{string, list<string>, string}>
     */
    public static function addressings(): iterable
    {
        yield 'name added' => ['Je ne crois pas aux fantômes.', ['Loutre curieuse'], 'Loutre curieuse, je ne crois pas aux fantômes.'];
        yield 'several visitors' => ['Bonne question !', ['Loutre curieuse', 'Hibou rêveur'], 'Loutre curieuse, Hibou rêveur, bonne question !'];
        yield 'already addressed' => ['Loutre curieuse, bonne question !', ['Loutre curieuse'], 'Loutre curieuse, bonne question !'];
        yield 'name followed by something else' => ['Hibou rêveur sourit, tu as raison.', ['Hibou rêveur'], 'Hibou rêveur sourit, tu as raison.'];
        yield 'name followed by a colon' => ['Loutre curieuse : je ne sais pas.', ['Loutre curieuse'], 'Loutre curieuse : je ne sais pas.'];
        yield 'agent name kept capitalized' => ['Alan a tort, évidemment.', ['Loutre curieuse'], 'Loutre curieuse, Alan a tort, évidemment.'];
        yield 'acronym kept' => ['IA ou pas, je doute.', ['Loutre curieuse'], 'Loutre curieuse, IA ou pas, je doute.'];
        yield 'name inside the reply' => ['Merci, Loutre curieuse !', ['Loutre curieuse'], 'Merci, Loutre curieuse !'];
        yield 'animal alone inside the reply' => ['Loutre, tu es drôle !', ['Loutre curieuse'], 'Loutre, tu es drôle !'];
        yield 'animal as a plain word' => ['Les loutres nagent bien.', ['Loutre curieuse'], 'Loutre curieuse, les loutres nagent bien.'];
        yield 'accented name' => ['Ça me plaît.', ['Écureuil espiègle'], 'Écureuil espiègle, ça me plaît.'];
        yield 'nobody waiting' => ['Je ne crois pas aux fantômes.', [], 'Je ne crois pas aux fantômes.'];
        yield 'empty reply' => ['', ['Loutre curieuse'], ''];
    }

    public function testAQuotedReplyToAVisitorIsNotAddressedTwice(): void
    {
        self::assertSame('Loutre curieuse, je ne t’ai jamais vu !', ReplyCleaner::clean('« Loutre curieuse, je ne t’ai jamais vu ! »', ['Loutre curieuse']));
    }

    public function testTheNameComesOnTopOfTheLengthLimit(): void
    {
        $reply = ReplyCleaner::clean(str_repeat('é', 300), ['Loutre curieuse']);

        self::assertStringStartsWith('Loutre curieuse, é', $reply);
        self::assertSame(ReplyCleaner::MAX_LENGTH + mb_strlen('Loutre curieuse, '), mb_strlen($reply));
    }

    public function testTheNamesOfTheVisitorsDoNotCountInTheLengthLimit(): void
    {
        $raw = 'Libellule malicieuse, '.str_repeat('é', ReplyCleaner::MAX_LENGTH);

        self::assertSame($raw, ReplyCleaner::clean($raw, ['Libellule malicieuse']));
        self::assertFalse(ReplyCleaner::exceedsMaxLength($raw, ['Libellule malicieuse']));
        self::assertTrue(ReplyCleaner::exceedsMaxLength($raw.'é', ['Libellule malicieuse']));
    }

    public function testADecomposedAccentCountsAsOneCharacter(): void
    {
        self::assertFalse(ReplyCleaner::exceedsMaxLength(str_repeat("e\u{301}", ReplyCleaner::MAX_LENGTH)));
    }

    public function testACutReplyNeverExceedsTheMaximumLength(): void
    {
        self::assertLessThanOrEqual(ReplyCleaner::MAX_LENGTH, mb_strlen(ReplyCleaner::clean(str_repeat('é', 300))));
        self::assertLessThanOrEqual(ReplyCleaner::MAX_LENGTH, mb_strlen(ReplyCleaner::clean(str_repeat('ééé ', 80))));
        self::assertLessThanOrEqual(ReplyCleaner::MAX_LENGTH, mb_strlen(ReplyCleaner::clean(str_repeat('é', 101).' fin')));
    }
}
