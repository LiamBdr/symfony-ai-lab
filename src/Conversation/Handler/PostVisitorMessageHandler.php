<?php

namespace App\Conversation\Handler;

use App\Conversation\Author;
use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationStore;
use App\Conversation\Interest\InterestJudge;
use App\Conversation\Interest\InterestJudgmentFailedException;
use App\Conversation\Message\PostVisitorMessage;
use App\Conversation\Message\RunTurn;
use App\Conversation\ReplyBudget;
use App\Conversation\Status;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class PostVisitorMessageHandler
{
    public function __construct(
        private ConversationStore $store,
        private ConversationPublisher $publisher,
        private InterestJudge $judge,
        private ReplyBudget $budget,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(PostVisitorMessage $message): void
    {
        $state = $this->store->load();
        if ($state->epoch !== $message->epoch) {
            return;
        }

        $entry = $message->entry;
        if (!$state->contains($entry->id)) {
            $state->append($entry);
            $state->grantTurns($this->turnsFor($entry->text));
            $addressee = Author::addressedIn($entry->text);
            if ($addressee !== null) {
                $state->giveFloorTo($addressee);
            }

            try {
                $state->recordEvent($this->publisher->visitor($state->epoch, $entry));
            } catch (MercureException $e) {
                $this->logger->warning('Unable to republish the intervention: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
            }
        }

        $isIdle = \in_array($state->status, [Status::Paused, Status::Waiting], true);
        if ($isIdle) {
            $state->advance($this->clock->now());
        }

        $this->store->save($state);

        if ($isIdle) {
            $this->bus->dispatch(new RunTurn($state->epoch, $state->tick));
        }
    }

    private function turnsFor(string $text): int
    {
        try {
            $interest = $this->judge->judge($text);
        } catch (InterestJudgmentFailedException $e) {
            $this->logger->warning('Unable to judge the intervention, drawing the replies at random: {message}', ['message' => $e->getMessage(), 'exception' => $e]);

            return $this->budget->fallback();
        }

        $turns = $this->budget->forInterest($interest);
        $this->logger->debug('Intervention judged {interest}/3, {turns} reply(ies) granted.', ['interest' => $interest, 'turns' => $turns]);

        return $turns;
    }
}
