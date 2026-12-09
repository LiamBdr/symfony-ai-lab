<?php

namespace App\Conversation;

use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;

final class TurnPromptBuilder
{
    public const int CONTEXT_WINDOW = 12;

    public function build(ConversationState $state, Author $speaker): MessageBag
    {
        $entries = \array_slice($state->messages, -self::CONTEXT_WINDOW);
        if ([] === $entries) {
            return new MessageBag(Message::ofUser(\sprintf('Lance la conversation avec %s en lui posant une question simple sur une idée ou une opinion.', $speaker->partner()->label())));
        }

        $messages = [];
        $otherVoices = [];
        foreach ($entries as $entry) {
            if ($entry->author !== $speaker) {
                $otherVoices[] = \sprintf('%s : %s', $entry->label, $entry->text);

                continue;
            }

            if ([] !== $otherVoices) {
                $messages[] = Message::ofUser(implode("\n\n", $otherVoices));
                $otherVoices = [];
            }

            $messages[] = Message::ofAssistant($entry->text);
        }

        $waitingVisitors = $state->waitingVisitorLabels();
        if ([] !== $waitingVisitors) {
            $alone = 1 === \count($waitingVisitors);
            $otherVoices[] = \sprintf(
                '%s %s de te parler : %s.',
                implode(' et ', $waitingVisitors),
                $alone ? 'vient' : 'viennent',
                $alone ? 'réponds-lui' : 'réponds-leur',
            );
        }

        $messages[] = Message::ofUser([] !== $otherVoices ? implode("\n\n", $otherVoices) : 'Continue la conversation.');

        return new MessageBag(...$messages);
    }
}
