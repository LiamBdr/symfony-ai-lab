<?php

namespace App\Tests\Conversation;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationState;
use App\Conversation\TurnPromptBuilder;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Platform\Message\AssistantMessage;
use Symfony\AI\Platform\Message\MessageInterface;
use Symfony\AI\Platform\Message\UserMessage;

final class TurnPromptBuilderTest extends TestCase
{
    public function testAnEmptyConversationAsksTheSpeakerToOpenIt(): void
    {
        $messages = new TurnPromptBuilder()->build(ConversationState::initial(), Author::Ada)->getMessages();

        self::assertSame(['user: Lance la conversation avec Alan en lui posant une question simple sur une idée ou une opinion.'], self::describe($messages));
    }

    public function testOwnRepliesAreAssistantMessagesAndOthersAreMergedUserMessages(): void
    {
        $state = ConversationState::initial();
        $state->append(self::entry('1', Author::Ada, 'Salut Alan !'));
        $state->append(self::entry('2', Author::Alan, 'Salut Ada.'));
        $state->append(self::entry('3', Author::Visitor, 'Vous parlez de quoi ?'));
        $state->append(self::entry('4', Author::Ada, 'De tout et de rien !'));

        $messages = new TurnPromptBuilder()->build($state, Author::Alan)->getMessages();

        self::assertSame([
            'user: Ada : Salut Alan !',
            'assistant: Salut Ada.',
            "user: Visiteur 4F2A : Vous parlez de quoi ?\n\nAda : De tout et de rien !",
        ], self::describe($messages));
    }

    public function testVisitorsWaitingForAnAnswerAreAddressedFirst(): void
    {
        $state = ConversationState::initial();
        $state->append(self::entry('1', Author::Alan, 'Bonjour.'));
        $state->append(self::entry('2', Author::Visitor, 'Vous parlez de quoi ?'));
        $state->append(new ConversationEntry('3', Author::Visitor, 'Visiteur 9C1D', 'Et du miel ?', new \DateTimeImmutable('2026-10-20 12:00:00')));

        $messages = new TurnPromptBuilder()->build($state, Author::Ada)->getMessages();

        self::assertSame(
            "user: Alan : Bonjour.\n\nVisiteur 4F2A : Vous parlez de quoi ?\n\nVisiteur 9C1D : Et du miel ?\n\nVisiteur 4F2A et Visiteur 9C1D viennent de te parler : réponds-leur.",
            self::describe($messages)[0],
        );
    }

    public function testVisitorsAlreadyAnsweredAreNotPointedOut(): void
    {
        $state = ConversationState::initial();
        $state->append(self::entry('1', Author::Visitor, 'Vous parlez de quoi ?'));
        $state->append(self::entry('2', Author::Alan, 'De tout, Visiteur 4F2A.'));

        $messages = new TurnPromptBuilder()->build($state, Author::Ada)->getMessages();

        self::assertSame("user: Visiteur 4F2A : Vous parlez de quoi ?\n\nAlan : De tout, Visiteur 4F2A.", self::describe($messages)[0]);
    }

    public function testOnlyTheLatestMessagesAreSentToTheModel(): void
    {
        $state = ConversationState::initial();
        for ($i = 1; $i <= 20; ++$i) {
            $state->append(self::entry((string) $i, $i % 2 === 0 ? Author::Alan : Author::Ada, "Message {$i}"));
        }

        $messages = new TurnPromptBuilder()->build($state, Author::Ada)->getMessages();

        self::assertCount(TurnPromptBuilder::CONTEXT_WINDOW, $messages);
        self::assertSame(\sprintf('assistant: Message %d', 21 - TurnPromptBuilder::CONTEXT_WINDOW), self::describe($messages)[0]);
    }

    public function testTheContextAlwaysEndsWithAUserMessage(): void
    {
        $state = ConversationState::initial();
        $state->append(self::entry('1', Author::Alan, 'Bonjour.'));
        $state->append(self::entry('2', Author::Ada, 'Bonjour Alan !'));

        $messages = new TurnPromptBuilder()->build($state, Author::Ada)->getMessages();

        self::assertSame('user: Continue la conversation.', self::describe($messages)[2]);
    }

    /**
     * @param list<MessageInterface> $messages
     *
     * @return list<string>
     */
    private static function describe(array $messages): array
    {
        return array_map(static fn (MessageInterface $message): string => match (true) {
            $message instanceof UserMessage => 'user: '.$message->asText(),
            $message instanceof AssistantMessage => 'assistant: '.$message->asText(),
            default => $message::class,
        }, $messages);
    }

    private static function entry(string $id, Author $author, string $text): ConversationEntry
    {
        $label = $author === Author::Visitor ? 'Visiteur 4F2A' : $author->label();

        return new ConversationEntry($id, $author, $label, $text, new \DateTimeImmutable('2026-10-20 12:00:00'));
    }
}
