<?php

namespace App\Conversation\Handler;

use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationStore;
use App\Conversation\Message\ResetConversation;
use App\Conversation\Message\RunTurn;
use App\Conversation\ReplyBudget;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class ResetConversationHandler
{
    public function __construct(
        private ConversationStore $store,
        private ConversationPublisher $publisher,
        private ReplyBudget $budget,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ResetConversation $message): void
    {
        $state = $this->store->load();
        $state->reset();
        $state->grantTurns($this->budget->opening());
        $state->advance($this->clock->now());

        try {
            $state->recordEvent($this->publisher->reset($state->epoch, $message->requestedBy));
        } catch (MercureException $e) {
            $this->logger->warning('Unable to publish the conversation reset: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }

        $this->store->save($state);
        $this->bus->dispatch(new RunTurn($state->epoch, $state->tick));
    }
}
