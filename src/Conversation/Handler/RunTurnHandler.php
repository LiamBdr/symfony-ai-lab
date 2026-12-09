<?php

namespace App\Conversation\Handler;

use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use App\Conversation\Generation\GenerationFailedException;
use App\Conversation\Generation\ReplyGenerator;
use App\Conversation\Generation\ReplyStream;
use App\Conversation\Message\RunTurn;
use App\Conversation\Presence\PresenceUnavailableException;
use App\Conversation\Presence\ViewerCounter;
use App\Conversation\ReplyCleaner;
use App\Conversation\Status;
use App\Conversation\TurnPromptBuilder;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Mercure\Exception\ExceptionInterface as MercureException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Uid\Uuid;

#[AsMessageHandler]
final readonly class RunTurnHandler
{
    public const int PRESENCE_POLL_DELAY_MS = 5000;
    public const array FAILURE_DELAYS_MS = [15000, 30000, 60000];
    public const int POLL_INTERVAL_MICROSECONDS = 200_000;

    public function __construct(
        private ConversationStore $store,
        private ConversationPublisher $publisher,
        private ViewerCounter $viewers,
        private ReplyGenerator $generator,
        private TurnPromptBuilder $promptBuilder,
        private MessageBusInterface $bus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RunTurn $message): void
    {
        $state = $this->store->load();
        if (!$state->isAt($message->epoch, $message->tick)) {
            $this->logger->debug('Ignoring stale turn {epoch}/{tick}.', ['epoch' => $message->epoch, 'tick' => $message->tick]);

            return;
        }

        if ($state->isWaitingForVisitor()) {
            $this->idle($state, Status::Waiting);

            return;
        }

        try {
            $viewers = $this->viewers->count();
        } catch (PresenceUnavailableException $e) {
            $this->fail($state, $e);

            return;
        }

        $this->logger->debug('{viewers} viewer(s) watching the conversation.', ['viewers' => $viewers]);

        if (0 === $viewers) {
            $this->idle($state, Status::Paused);

            return;
        }

        $this->play($state);
    }

    private function idle(ConversationState $state, Status $status): void
    {
        $this->announce($state, $status);
        $state->advance($this->clock->now());
        $this->store->save($state);
        $this->bus->dispatch(new RunTurn($state->epoch, $state->tick), [new DelayStamp(self::PRESENCE_POLL_DELAY_MS)]);
    }

    private function play(ConversationState $state): void
    {
        $this->announce($state, Status::Running);
        $turn = $state->startTurn(Uuid::v7()->toRfc4122());
        $visitors = $state->waitingVisitorLabels();
        $names = [] === $visitors ? 0 : mb_strlen(implode(', ', $visitors).', ');
        $text = '';

        try {
            $state->recordEvent($this->publisher->typing($state->epoch, $turn));
            $this->store->save($state);
            $stream = $this->generator->generate($turn->speaker, $this->promptBuilder->build($state, $turn->speaker));
            $checkedAt = $this->clock->now();

            foreach ($stream->chunks() as $chunk) {
                $text .= $chunk;
                if (ReplyCleaner::exceedsMaxLength($text, $names)) {
                    $stream->cancel();

                    break;
                }

                if ($this->microsecondsSince($checkedAt) < self::POLL_INTERVAL_MICROSECONDS) {
                    continue;
                }

                if ($this->stopsHere($state, $stream)) {
                    return;
                }

                $checkedAt = $this->clock->now();
            }

            if ($this->stopsHere($state, $stream)) {
                return;
            }
        } catch (GenerationFailedException|MercureException $e) {
            $this->fail($state, $e);

            return;
        }

        $reply = ReplyCleaner::address(ReplyCleaner::clean($text, $names), $visitors);
        if (mb_strlen($reply) > ReplyCleaner::MAX_LENGTH + $names) {
            $reply = ReplyCleaner::address(ReplyCleaner::clean($text), $visitors);
        }

        if ('' === $reply) {
            $this->fail($state, new GenerationFailedException('The model returned an empty reply.'));

            return;
        }

        $entry = $state->completeTurn($reply, $this->clock->now());
        $state->advance($this->clock->now());

        try {
            $state->recordEvent($this->publisher->message($state->epoch, $entry));
        } catch (MercureException $e) {
            $this->logger->warning('Unable to publish the reply: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }

        $this->store->save($state);
        $this->bus->dispatch(new RunTurn($state->epoch, $state->tick));
    }

    private function stopsHere(ConversationState $state, ReplyStream $stream): bool
    {
        if ($this->store->isCancelRequested($state->epoch)) {
            $stream->cancel();
            $state->abortTurn();
            $this->store->save($state);

            return true;
        }

        $visitorEntryId = $this->store->pendingInterrupt($state->epoch);
        if (null === $visitorEntryId) {
            return false;
        }

        if ($state->contains($visitorEntryId) || !$state->canRestart()) {
            return false;
        }

        $stream->cancel();
        $this->store->clearInterrupt();
        $state->restartTurn();
        $state->advance($this->clock->now());
        $this->store->save($state);
        $this->bus->dispatch(new RunTurn($state->epoch, $state->tick));

        return true;
    }

    private function fail(ConversationState $state, \Throwable $error): void
    {
        $this->logger->warning('Conversation turn failed: {message}', ['message' => $error->getMessage(), 'exception' => $error]);

        $failures = $state->recordFailure();
        $this->announce($state, Status::Unavailable);
        $state->advance($this->clock->now());
        $this->store->save($state);

        $delay = self::FAILURE_DELAYS_MS[min($failures, \count(self::FAILURE_DELAYS_MS)) - 1];
        $this->bus->dispatch(new RunTurn($state->epoch, $state->tick), [new DelayStamp($delay)]);
    }

    private function announce(ConversationState $state, Status $status): void
    {
        if (!$state->changeStatus($status)) {
            return;
        }

        try {
            $state->recordEvent($this->publisher->status($state->epoch, $status));
        } catch (MercureException $e) {
            $this->logger->warning('Unable to publish the conversation status: {message}', ['message' => $e->getMessage(), 'exception' => $e]);
        }
    }

    private function microsecondsSince(\DateTimeImmutable $moment): int
    {
        return (int) $this->clock->now()->format('Uu') - (int) $moment->format('Uu');
    }
}
