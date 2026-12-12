<?php

namespace App\Tests\Conversation\Handler;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use App\Conversation\Handler\PostVisitorMessageHandler;
use App\Conversation\Interest\InterestJudgmentFailedException;
use App\Conversation\Message\PostVisitorMessage;
use App\Conversation\Message\RunTurn;
use App\Conversation\ReplyBudget;
use App\Conversation\Status;
use App\Tests\Support\FakeInterestJudge;
use App\Tests\Support\RecordingHub;
use App\Tests\Support\SpyMessageBus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class PostVisitorMessageHandlerTest extends TestCase
{
    private ConversationStore $store;
    private RecordingHub $hub;
    private SpyMessageBus $bus;
    private FakeInterestJudge $judge;

    protected function setUp(): void
    {
        $this->store = new ConversationStore(new ArrayAdapter());
        $this->hub = new RecordingHub();
        $this->bus = new SpyMessageBus();
    }

    public function testTheInterventionJoinsTheHistory(): void
    {
        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        $entry = $this->store->load()->messages[0];
        self::assertSame('v1', $entry->id);
        self::assertSame(Author::Visitor, $entry->author);
        self::assertSame('Visiteur 4F2A', $entry->label);
        self::assertSame('Salut !', $entry->text);
    }

    public function testTheInterventionIsRepublishedAndItsEventRecorded(): void
    {
        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        self::assertSame(['visitor'], $this->hub->types());
        self::assertSame(0, $this->hub->payload(0)['epoch']);
        self::assertSame('event-1', $this->store->load()->lastEventId);
    }

    public function testTheInterventionIsSavedEvenWhenTheHubIsDown(): void
    {
        $this->hub->failPublications();

        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        $state = $this->store->load();
        self::assertSame('v1', $state->messages[0]->id);
        self::assertNull($state->lastEventId);
    }

    public function testAnInterventionFromAPreviousEpochIsDropped(): void
    {
        $state = ConversationState::initial();
        $state->reset();
        $this->store->save($state);

        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Trop tard', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        self::assertSame([], $this->store->load()->messages);
        self::assertSame([], $this->hub->updates);
        self::assertSame([], $this->judge->messages);
    }

    #[DataProvider('idleStatuses')]
    public function testAnInterventionWakesAnIdleConversationUpImmediately(Status $status): void
    {
        $this->store->save($this->stateAtTickFour($status));

        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Il y a quelqu’un ?', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        self::assertSame(5, $this->store->load()->tick);
        self::assertCount(1, $this->bus->envelopes);
        self::assertEquals(new RunTurn(0, 5), $this->bus->envelopes[0]->getMessage());
        self::assertNull($this->bus->envelopes[0]->last(DelayStamp::class));
    }

    /**
     * @return iterable<string, array{Status}>
     */
    public static function idleStatuses(): iterable
    {
        yield 'waiting for a visitor' => [Status::Waiting];
        yield 'paused' => [Status::Paused];
    }

    #[DataProvider('busyStatuses')]
    public function testAnInterventionDoesNotRelaunchABusyConversation(Status $status): void
    {
        $this->store->save($this->stateAtTickFour($status));

        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        self::assertSame(4, $this->store->load()->tick);
        self::assertSame([], $this->bus->envelopes);
    }

    /**
     * @return iterable<string, array{Status}>
     */
    public static function busyStatuses(): iterable
    {
        yield 'running' => [Status::Running];
        yield 'unavailable' => [Status::Unavailable];
    }

    #[DataProvider('idleStatuses')]
    public function testARetriedInterventionIsRecordedOnceAndStillWakesTheConversationUp(Status $status): void
    {
        $this->store->save($this->stateAtTickFour($status));
        $message = new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00')));
        $handler = $this->handler();

        $handler($message);
        $handler($message);

        $state = $this->store->load();
        self::assertCount(1, $state->messages);
        self::assertSame(['visitor'], $this->hub->types());
        self::assertSame(6, $state->tick);
        self::assertCount(1, $this->judge->messages);
        self::assertCount(2, $this->bus->envelopes);
        self::assertEquals(new RunTurn(0, 6), $this->bus->envelopes[1]->getMessage());
    }

    #[DataProvider('busyStatuses')]
    public function testARetriedInterventionIsRecordedOnceInABusyConversation(Status $status): void
    {
        $this->store->save($this->stateAtTickFour($status));
        $message = new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00')));

        $this->handler()($message);
        $this->handler()($message);

        self::assertCount(1, $this->store->load()->messages);
        self::assertSame(['visitor'], $this->hub->types());
        self::assertSame([], $this->bus->envelopes);
    }

    public function testTheInterestOfTheInterventionSetsHowManyRepliesFollow(): void
    {
        $this->handler(1)(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Loutre curieuse', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        self::assertSame(['Salut !'], $this->judge->messages);
        self::assertSame(1, $this->store->load()->autonomousBudget);
    }

    public function testAFailedJudgmentDrawsTheRepliesAtRandomAndKeepsTheConversationGoing(): void
    {
        $this->store->save($this->stateAtTickFour(Status::Waiting));

        $this->handler(new InterestJudgmentFailedException('Ollama injoignable'))(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Loutre curieuse', 'Salut !', new \DateTimeImmutable('2026-10-20 12:00:00'))));

        $state = $this->store->load();
        self::assertSame('v1', $state->messages[0]->id);
        self::assertContains($state->autonomousBudget, [1, 2, 3, 4]);
        self::assertEquals(new RunTurn(0, 5), $this->bus->envelopes[0]->getMessage());
    }

    public function testTheAgentNamedByTheVisitorSpeaksNext(): void
    {
        $state = ConversationState::initial();
        $state->startTurn('t1');
        $state->completeTurn('Bonjour Alan !', new \DateTimeImmutable('2026-10-20 12:00:00'));
        $this->store->save($state);

        $this->handler()(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Panda enjoué', 'Ada, embrasse-moi', new \DateTimeImmutable('2026-10-20 12:00:01'))));

        self::assertSame(Author::Ada, $this->store->load()->nextSpeaker);
    }

    public function testTheLatestInterventionSetsTheBudget(): void
    {
        $this->handler(3)(new PostVisitorMessage(0, new ConversationEntry('v1', Author::Visitor, 'Loutre curieuse', 'Et la mort ?', new \DateTimeImmutable('2026-10-20 12:00:00'))));
        $this->handler(1)(new PostVisitorMessage(0, new ConversationEntry('v2', Author::Visitor, 'Hibou rêveur', 'lol', new \DateTimeImmutable('2026-10-20 12:00:01'))));

        self::assertSame(1, $this->store->load()->autonomousBudget);
    }

    private function stateAtTickFour(Status $status): ConversationState
    {
        $state = ConversationState::initial();
        for ($i = 0; $i < 4; ++$i) {
            $state->advance(new \DateTimeImmutable('2026-10-20 12:00:00'));
        }
        $state->changeStatus($status);

        return $state;
    }

    private function handler(int|InterestJudgmentFailedException $answer = 2): PostVisitorMessageHandler
    {
        $this->judge = new FakeInterestJudge($answer);

        return new PostVisitorMessageHandler($this->store, new ConversationPublisher($this->hub), $this->judge, new ReplyBudget(), $this->bus, new MockClock('2026-10-20 12:00:00'), new NullLogger());
    }
}
