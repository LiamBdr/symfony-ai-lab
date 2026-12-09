<?php

namespace App\Tests\Conversation\Handler;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use App\Conversation\Handler\ResetConversationHandler;
use App\Conversation\Handler\RunTurnHandler;
use App\Conversation\Message\ResetConversation;
use App\Conversation\Message\RunTurn;
use App\Conversation\ReplyBudget;
use App\Conversation\TurnPromptBuilder;
use App\Tests\Support\FakeReplyGenerator;
use App\Tests\Support\FakeViewerCounter;
use App\Tests\Support\RecordingHub;
use App\Tests\Support\SpyMessageBus;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class ResetConversationHandlerTest extends TestCase
{
    private ConversationStore $store;
    private RecordingHub $hub;
    private SpyMessageBus $bus;
    private MockClock $clock;

    protected function setUp(): void
    {
        $this->store = new ConversationStore(new ArrayAdapter());
        $this->hub = new RecordingHub();
        $this->bus = new SpyMessageBus();
        $this->clock = new MockClock('2026-10-20 12:00:00');
    }

    public function testAResetEmptiesTheConversationAndStartsANewChain(): void
    {
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('a1', Author::Alan, 'Alan', 'Bonjour.', $this->clock->now()));
        for ($i = 0; $i < 4; ++$i) {
            $state->advance($this->clock->now());
        }
        $this->store->save($state);

        $this->resetHandler()(new ResetConversation('Visiteur 4F2A'));

        $state = $this->store->load();
        self::assertSame(1, $state->epoch);
        self::assertSame(5, $state->tick);
        self::assertSame([], $state->messages);
        self::assertSame('event-1', $state->lastEventId);
        self::assertSame(['reset'], $this->hub->types());
        self::assertSame(['epoch' => 1, 'requestedBy' => 'Visiteur 4F2A'], $this->hub->payload(0));
        self::assertCount(1, $this->bus->envelopes);
        self::assertEquals(new RunTurn(1, 5), $this->bus->envelopes[0]->getMessage());
        self::assertNull($this->bus->envelopes[0]->last(DelayStamp::class));
    }

    public function testTheDelayedTurnOfThePreviousEpochDiesAfterAResetDuringAPause(): void
    {
        $state = ConversationState::initial();
        $state->advance($this->clock->now());
        $state->advance($this->clock->now());
        $this->store->save($state);

        $this->resetHandler()(new ResetConversation('Visiteur 4F2A'));
        $runTurn = new RunTurnHandler($this->store, new ConversationPublisher($this->hub), new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, ['Salut']), new TurnPromptBuilder(), $this->bus, $this->clock, new NullLogger());
        $runTurn(new RunTurn(0, 2));

        self::assertSame(['reset'], $this->hub->types());
        self::assertCount(1, $this->bus->envelopes);
        self::assertEquals(new RunTurn(1, 3), $this->bus->envelopes[0]->getMessage());
        self::assertSame(3, $this->store->load()->tick);
    }

    public function testAResetGrantsTheAgentsThreeToFiveTurns(): void
    {
        $state = ConversationState::initial();
        $state->grantTurns(1);
        $this->store->save($state);

        $this->resetHandler()(new ResetConversation('Loutre curieuse'));

        self::assertContains($this->store->load()->autonomousBudget, [3, 4, 5]);
    }

    private function resetHandler(): ResetConversationHandler
    {
        return new ResetConversationHandler($this->store, new ConversationPublisher($this->hub), new ReplyBudget(), $this->bus, $this->clock, new NullLogger());
    }
}
