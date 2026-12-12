<?php

namespace App\Tests\Conversation\Handler;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationPublisher;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use App\Conversation\Generation\GenerationFailedException;
use App\Conversation\Generation\ReplyGenerator;
use App\Conversation\Handler\RunTurnHandler;
use App\Conversation\Message\RunTurn;
use App\Conversation\Presence\PresenceUnavailableException;
use App\Conversation\Presence\ViewerCounter;
use App\Conversation\ReplyCleaner;
use App\Conversation\Status;
use App\Conversation\TurnPromptBuilder;
use App\Tests\Support\FakeReplyGenerator;
use App\Tests\Support\FakeViewerCounter;
use App\Tests\Support\Payload;
use App\Tests\Support\RecordingHub;
use App\Tests\Support\SpyMessageBus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;

final class RunTurnHandlerTest extends TestCase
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

    public function testAStaleTurnIsIgnored(): void
    {
        $state = ConversationState::initial();
        for ($i = 0; $i < 3; ++$i) {
            $state->advance($this->clock->now());
        }
        $this->store->save($state);

        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, ['Salut']))(new RunTurn(0, 2));

        self::assertSame([], $this->hub->updates);
        self::assertSame([], $this->bus->envelopes);
        self::assertSame(3, $this->store->load()->tick);
    }

    public function testWithoutViewersTheConversationWaitsAndChecksAgainLater(): void
    {
        $this->handler(new FakeViewerCounter(0), new FakeReplyGenerator($this->clock))(new RunTurn(0, 0));

        self::assertSame([], $this->hub->updates);
        self::assertSame(1, $this->store->load()->tick);
        $this->assertLastDispatch(new RunTurn(0, 1), RunTurnHandler::PRESENCE_POLL_DELAY_MS);
    }

    public function testARunningConversationAnnouncesItsPause(): void
    {
        $state = ConversationState::initial();
        $state->changeStatus(Status::Running);
        $this->store->save($state);

        $this->handler(new FakeViewerCounter(0), new FakeReplyGenerator($this->clock))(new RunTurn(0, 0));

        self::assertSame(['status'], $this->hub->types());
        self::assertSame('paused', $this->hub->lastPayload('status')['status']);
        self::assertSame(Status::Paused, $this->store->load()->status);
    }

    public function testATurnAnnouncesWhoIsTypingThenPublishesTheReply(): void
    {
        $generator = new FakeReplyGenerator($this->clock, ['Bonjour', ' à', ' tous !']);

        $this->handler(new FakeViewerCounter(2), $generator)(new RunTurn(0, 0));

        self::assertSame(['status', 'typing', 'message'], $this->hub->types());
        self::assertSame('running', $this->hub->payload(0)['status']);
        self::assertSame(['epoch' => 0, 'speaker' => 'ada', 'label' => 'Ada'], $this->hub->payload(1));
        self::assertSame('Bonjour à tous !', Payload::get($this->hub->payload(2), 'entry.text'));
        self::assertSame([Author::Ada], $generator->speakers);

        $state = $this->store->load();
        self::assertSame('Bonjour à tous !', $state->messages[0]->text);
        self::assertSame(Author::Ada, $state->messages[0]->author);
        self::assertSame(Author::Alan, $state->nextSpeaker);
        self::assertSame(Status::Running, $state->status);
        self::assertNull($state->current);
        self::assertSame(1, $state->tick);
        self::assertSame('event-3', $state->lastEventId);
        $this->assertLastDispatch(new RunTurn(0, 1), null);
    }

    public function testAReplyToAVisitorAlwaysStartsWithTheirName(): void
    {
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Loutre curieuse', 'Vous croyez aux fantômes ?', $this->clock->now()));
        $this->store->save($state);

        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, ['Je ne crois ', 'pas aux fantômes.']))(new RunTurn(0, 0));

        self::assertSame('Loutre curieuse, je ne crois pas aux fantômes.', Payload::get($this->hub->lastPayload('message'), 'entry.text'));
    }

    public function testTheNamesOfTheVisitorsDoNotEatTheLengthOfTheReply(): void
    {
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Libellule malicieuse', 'Et les cauchemars ?', $this->clock->now()));
        $this->store->save($state);
        $reply = 'Libellule malicieuse, '.str_repeat('cauchemar ', 8).'en couleur.';
        $generator = new FakeReplyGenerator($this->clock, [$reply]);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertFalse($generator->streams[0]->cancelled);
        self::assertSame($reply, Payload::get($this->hub->lastPayload('message'), 'entry.text'));
    }

    public function testAReplyThatForgetsTheNamesStaysWithinTheLimitOnceTheyAreAdded(): void
    {
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Libellule malicieuse', 'Et les cauchemars ?', $this->clock->now()));
        $state->append(new ConversationEntry('v2', Author::Visitor, 'Écureuil audacieux', 'Et les rêves ?', $this->clock->now()));
        $this->store->save($state);

        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, [str_repeat('rêve ', 40)]))(new RunTurn(0, 0));

        $text = Payload::get($this->hub->lastPayload('message'), 'entry.text');
        self::assertIsString($text);
        self::assertStringStartsWith('Libellule malicieuse, Écureuil audacieux, rêve', $text);
        self::assertLessThanOrEqual(ReplyCleaner::MAX_LENGTH + mb_strlen('Libellule malicieuse, Écureuil audacieux, '), mb_strlen($text));
    }

    public function testAResetRequestCancelsTheTurnInProgress(): void
    {
        $this->store->requestCancel(0);
        $generator = new FakeReplyGenerator($this->clock, ['Bon', 'jour']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertTrue($generator->streams[0]->cancelled);
        self::assertNotContains('message', $this->hub->types());
        $state = $this->store->load();
        self::assertNull($state->current);
        self::assertSame([], $state->messages);
        self::assertSame([], $this->bus->envelopes);
    }

    public function testAResetRequestedWhileTheStreamEndsBeforeThePollAbortsTheTurn(): void
    {
        $this->store->requestCancel(0);
        $generator = new FakeReplyGenerator($this->clock, ['Bonjour'], 0.05);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertNotContains('message', $this->hub->types());
        $state = $this->store->load();
        self::assertNull($state->current);
        self::assertSame([], $state->messages);
        self::assertSame([], $this->bus->envelopes);
    }

    public function testAnInterventionDuringTheGenerationRestartsTheSameSpeaker(): void
    {
        $this->store->requestInterrupt(0, 'v9');
        $generator = new FakeReplyGenerator($this->clock, ['Bon', 'jour']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        $this->assertRestarted($generator, 1);
    }

    public function testAnInterventionArrivingAsTheStreamEndsRestartsTheReply(): void
    {
        $this->store->requestInterrupt(0, 'v9');
        $generator = new FakeReplyGenerator($this->clock, ['Bonjour'], 0.05);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        $this->assertRestarted($generator, 1);
    }

    public function testSeveralInterventionsDuringOneGenerationRestartItOnce(): void
    {
        $this->store->requestInterrupt(0, 'v8');
        $this->store->requestInterrupt(0, 'v9');
        $generator = new FakeReplyGenerator($this->clock, ['Bon', 'jour']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        $this->assertRestarted($generator, 1);
        self::assertCount(1, $this->bus->envelopes);
    }

    public function testAnInterventionAlreadyInTheContextDoesNotInterrupt(): void
    {
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut !', $this->clock->now()));
        $this->store->save($state);
        $this->store->requestInterrupt(0, 'v1');

        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, ['Visiteur 4F2A, ', 'bonjour !']))(new RunTurn(0, 0));

        self::assertContains('message', $this->hub->types());
        self::assertSame('v1', $this->store->pendingInterrupt(0));
        self::assertSame(0, $this->store->load()->restarts);
    }

    public function testAReplyIsRestartedAtMostTwice(): void
    {
        $state = ConversationState::initial();
        for ($i = 1; $i <= ConversationState::MAX_RESTARTS; ++$i) {
            $state->startTurn("t{$i}");
            $state->restartTurn();
        }
        $this->store->save($state);
        $this->store->requestInterrupt(0, 'v9');
        $generator = new FakeReplyGenerator($this->clock, ['Bon', 'jour']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertFalse($generator->streams[0]->cancelled);
        self::assertContains('message', $this->hub->types());
        self::assertSame(0, $this->store->load()->restarts);
    }

    public function testAnInterventionFromAnotherEpochIsIgnored(): void
    {
        $this->store->requestInterrupt(1, 'v9');
        $generator = new FakeReplyGenerator($this->clock, ['Bon', 'jour']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertFalse($generator->streams[0]->cancelled);
        self::assertContains('message', $this->hub->types());
    }

    public function testAResetWinsOverAnIntervention(): void
    {
        $this->store->requestCancel(0);
        $this->store->requestInterrupt(0, 'v9');
        $generator = new FakeReplyGenerator($this->clock, ['Bon', 'jour']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertTrue($generator->streams[0]->cancelled);
        self::assertSame([], $this->bus->envelopes);
        self::assertSame(0, $this->store->load()->restarts);
    }

    #[DataProvider('unusableReplies')]
    public function testAnUnusableReplyIsAFailure(string $reply): void
    {
        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, [$reply]))(new RunTurn(0, 0));

        self::assertNotContains('message', $this->hub->types());
        self::assertSame('unavailable', $this->hub->lastPayload('status')['status']);
        $state = $this->store->load();
        self::assertSame([], $state->messages);
        self::assertSame(1, $state->consecutiveFailures);
        $this->assertLastDispatch(new RunTurn(0, 1), 15000);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unusableReplies(): iterable
    {
        yield 'blank' => ['   '];
        yield 'name only' => ['Ada :'];
    }

    public function testRepeatedFailuresAreRetriedLessAndLessOften(): void
    {
        $handler = $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, failure: new GenerationFailedException('Ollama is down.')));

        foreach ([15000, 30000, 60000, 60000] as $tick => $delay) {
            $handler(new RunTurn(0, $tick));
            $this->assertLastDispatch(new RunTurn(0, $tick + 1), $delay);
        }
    }

    public function testAnUnreachableHubIsAFailure(): void
    {
        $this->handler(new FakeViewerCounter(new PresenceUnavailableException('Hub down.')), new FakeReplyGenerator($this->clock))(new RunTurn(0, 0));

        self::assertSame(Status::Unavailable, $this->store->load()->status);
        $this->assertLastDispatch(new RunTurn(0, 1), 15000);
    }

    public function testAFailingHubDuringATurnIsAFailure(): void
    {
        $this->hub->failPublications();

        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, ['Salut']))(new RunTurn(0, 0));

        $state = $this->store->load();
        self::assertSame(Status::Unavailable, $state->status);
        self::assertSame([], $state->messages);
        $this->assertLastDispatch(new RunTurn(0, 1), 15000);
    }

    public function testTheConversationResumesAfterAFailure(): void
    {
        $state = ConversationState::initial();
        $state->recordFailure();
        $state->changeStatus(Status::Unavailable);
        $this->store->save($state);

        $this->handler(new FakeViewerCounter(1), new FakeReplyGenerator($this->clock, ['Me revoilà !']))(new RunTurn(0, 0));

        self::assertSame('running', $this->hub->payload(0)['status']);
        self::assertSame(0, $this->store->load()->consecutiveFailures);
    }

    public function testAfterSeveralAutonomousTurnsTheAgentsWaitForAVisitor(): void
    {
        $this->store->save($this->stateAfterAutonomousTurns());
        $generator = new FakeReplyGenerator($this->clock, ['Encore moi !']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, ConversationState::INITIAL_TURNS));

        self::assertSame([], $generator->speakers);
        self::assertSame(['status'], $this->hub->types());
        self::assertSame('waiting', $this->hub->lastPayload('status')['status']);
        self::assertSame(Status::Waiting, $this->store->load()->status);
        $this->assertLastDispatch(new RunTurn(0, ConversationState::INITIAL_TURNS + 1), RunTurnHandler::PRESENCE_POLL_DELAY_MS);
    }

    public function testAnInterventionWakesTheWaitingAgentsUp(): void
    {
        $state = $this->stateAfterAutonomousTurns();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Vous êtes là ?', $this->clock->now()));
        $this->store->save($state);
        $generator = new FakeReplyGenerator($this->clock, ['Oui, Visiteur 4F2A !']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, ConversationState::INITIAL_TURNS));

        self::assertCount(1, $generator->speakers);
        self::assertContains('message', $this->hub->types());
    }

    public function testAVisitorGrantedOneReplyGetsItThenTheAgentsWait(): void
    {
        $state = $this->stateAfterAutonomousTurns();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Loutre curieuse', 'Salut !', $this->clock->now()));
        $state->grantTurns(1);
        $this->store->save($state);
        $generator = new FakeReplyGenerator($this->clock, ['Bonjour !']);
        $handler = $this->handler(new FakeViewerCounter(1), $generator);

        $handler(new RunTurn(0, ConversationState::INITIAL_TURNS));
        $handler(new RunTurn(0, ConversationState::INITIAL_TURNS + 1));

        self::assertCount(1, $generator->speakers);
        self::assertSame('waiting', $this->hub->lastPayload('status')['status']);
        self::assertSame(Status::Waiting, $this->store->load()->status);
    }

    public function testATooLongReplyStopsTheGenerationAndIsCut(): void
    {
        $generator = new FakeReplyGenerator($this->clock, ['Les abeilles dansent. ', str_repeat('Elles dansent encore ', 6), 'et toujours.']);

        $this->handler(new FakeViewerCounter(1), $generator)(new RunTurn(0, 0));

        self::assertTrue($generator->streams[0]->cancelled);
        self::assertSame('Les abeilles dansent.', Payload::get($this->hub->lastPayload('message'), 'entry.text'));
    }

    private function stateAfterAutonomousTurns(): ConversationState
    {
        $state = ConversationState::initial();
        for ($i = 1; $i <= ConversationState::INITIAL_TURNS; ++$i) {
            $state->startTurn("t{$i}");
            $state->completeTurn('Réplique.', $this->clock->now());
            $state->advance($this->clock->now());
        }
        $state->changeStatus(Status::Running);

        return $state;
    }

    private function assertRestarted(FakeReplyGenerator $generator, int $restarts): void
    {
        self::assertTrue($generator->streams[0]->cancelled);
        self::assertNotContains('message', $this->hub->types());
        $state = $this->store->load();
        self::assertNull($state->current);
        self::assertSame([], $state->messages);
        self::assertSame($restarts, $state->restarts);
        self::assertSame(Author::Ada, $state->nextSpeaker);
        self::assertSame(1, $state->tick);
        self::assertNull($this->store->pendingInterrupt(0));
        $this->assertLastDispatch(new RunTurn(0, 1), null);
    }

    private function handler(ViewerCounter $viewers, ReplyGenerator $generator): RunTurnHandler
    {
        return new RunTurnHandler($this->store, new ConversationPublisher($this->hub), $viewers, $generator, new TurnPromptBuilder(), $this->bus, $this->clock, new NullLogger());
    }

    private function assertLastDispatch(RunTurn $expected, ?int $delay): void
    {
        $envelope = end($this->bus->envelopes);
        self::assertInstanceOf(Envelope::class, $envelope);
        self::assertEquals($expected, $envelope->getMessage());
        self::assertSame($delay, $envelope->last(DelayStamp::class)?->getDelay());
    }
}
