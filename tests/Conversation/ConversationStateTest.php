<?php

namespace App\Tests\Conversation;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationState;
use App\Conversation\Status;
use PHPUnit\Framework\TestCase;

final class ConversationStateTest extends TestCase
{
    private const string NOW = '2026-10-20 12:00:00';

    public function testAdvanceMovesToTheNextTickAndRefreshesTheState(): void
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);

        $state->advance($now);

        self::assertTrue($state->isAt(0, 1));
        self::assertFalse($state->isAt(0, 0));
        self::assertFalse($state->isStale($now->modify('+29 seconds'), 30));
        self::assertTrue($state->isStale($now->modify('+31 seconds'), 30));
    }

    public function testOnlyTheLatestMessagesAreKept(): void
    {
        $state = ConversationState::initial();

        for ($i = 1; $i <= 30; ++$i) {
            $state->append(self::entry("m{$i}", Author::Alan));
        }

        self::assertCount(ConversationState::DISPLAY_WINDOW, $state->messages);
        self::assertSame('m6', $state->messages[0]->id);
        self::assertSame('m30', $state->messages[24]->id);
    }

    public function testPendingVisitorsAreThoseAfterTheLastAgentReply(): void
    {
        $state = ConversationState::initial();
        $state->append(self::entry('v1', Author::Visitor));
        $state->append(self::entry('a1', Author::Alan));
        $state->append(self::entry('v2', Author::Visitor));
        $state->append(self::entry('v3', Author::Visitor));

        self::assertSame(['v2', 'v3'], $state->pendingVisitorIds());
    }

    public function testWaitingVisitorsAreNamedOnceInOrderOfArrival(): void
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Loutre curieuse', 'Salut', $now));
        $state->append(self::entry('a1', Author::Alan));
        $state->append(new ConversationEntry('v2', Author::Visitor, 'Hibou rêveur', 'Et toi ?', $now));
        $state->append(new ConversationEntry('v3', Author::Visitor, 'Loutre curieuse', 'Coucou', $now));
        $state->append(new ConversationEntry('v4', Author::Visitor, 'Hibou rêveur', 'Hé !', $now));

        self::assertSame(['Hibou rêveur', 'Loutre curieuse'], $state->waitingVisitorLabels());
    }

    public function testATurnBecomesAnEntryAndHandsOverToThePartner(): void
    {
        $state = ConversationState::initial();
        $state->recordFailure();
        $state->append(self::entry('v1', Author::Visitor));
        $now = new \DateTimeImmutable(self::NOW);

        $turn = $state->startTurn('t1');
        $entry = $state->completeTurn('Bonjour Visiteur !', $now);

        self::assertSame(Author::Ada, $turn->speaker);
        self::assertSame('t1', $entry->id);
        self::assertSame(Author::Ada, $entry->author);
        self::assertSame('Ada', $entry->label);
        self::assertSame('Bonjour Visiteur !', $entry->text);
        self::assertSame($entry, $state->messages[1]);
        self::assertNull($state->current);
        self::assertSame(Author::Alan, $state->nextSpeaker);
        self::assertSame(0, $state->consecutiveFailures);
    }

    public function testAFailureIsCountedAndDropsTheTurnInProgress(): void
    {
        $state = ConversationState::initial();
        $state->startTurn('t1');

        self::assertSame(1, $state->recordFailure());
        self::assertSame(2, $state->recordFailure());
        self::assertNull($state->current);
    }

    public function testAResetStartsANewEpochWithAnEmptyConversation(): void
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);
        $state->startTurn('t1');
        $state->completeTurn('Salut Alan.', $now);
        $state->startTurn('t2');
        $state->recordFailure();
        $state->startTurn('t3');

        $state->reset();

        self::assertSame(1, $state->epoch);
        self::assertSame([], $state->messages);
        self::assertNull($state->current);
        self::assertSame(0, $state->consecutiveFailures);
        self::assertSame(Author::Ada, $state->nextSpeaker);
    }

    public function testChangingTheStatusTellsWhetherItActuallyChanged(): void
    {
        $state = ConversationState::initial();

        self::assertFalse($state->changeStatus(Status::Paused));
        self::assertTrue($state->changeStatus(Status::Running));
        self::assertSame(Status::Running, $state->status);
    }

    public function testTheAgentsWaitForAVisitorAfterSeveralAutonomousTurns(): void
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);

        for ($i = 1; $i <= ConversationState::INITIAL_TURNS; ++$i) {
            self::assertFalse($state->isWaitingForVisitor());
            $state->startTurn("t{$i}");
            $state->completeTurn('Réplique.', $now);
        }

        self::assertTrue($state->isWaitingForVisitor());
    }

    public function testGrantedTurnsSetHowManyRepliesTheAgentsGive(): void
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);
        $state->append(self::entry('v1', Author::Visitor));
        $state->grantTurns(1);

        self::assertFalse($state->isWaitingForVisitor());
        $state->startTurn('t1');
        $state->completeTurn('Loutre curieuse, bonne question !', $now);

        self::assertTrue($state->isWaitingForVisitor());
    }

    public function testAnInterventionGivesTheAgentsNewAutonomousTurns(): void
    {
        $state = self::stateWaitingForVisitor();

        $state->append(self::entry('v1', Author::Visitor));

        self::assertFalse($state->isWaitingForVisitor());
        self::assertSame(0, $state->autonomousTurns);
    }

    public function testAResetGivesTheAgentsNewAutonomousTurns(): void
    {
        $state = self::stateWaitingForVisitor();

        $state->reset();

        self::assertFalse($state->isWaitingForVisitor());
    }

    public function testARestartKeepsTheSpeakerAndCountsTheRestarts(): void
    {
        $state = ConversationState::initial();

        $state->startTurn('t1');
        $state->restartTurn();

        self::assertNull($state->current);
        self::assertSame(Author::Ada, $state->nextSpeaker);
        self::assertSame(1, $state->restarts);
        self::assertTrue($state->canRestart());

        $state->startTurn('t2');
        $state->restartTurn();

        self::assertSame(ConversationState::MAX_RESTARTS, $state->restarts);
        self::assertFalse($state->canRestart());
    }

    public function testCompletingOrResettingClearsTheRestarts(): void
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);
        $state->startTurn('t1');
        $state->restartTurn();
        $state->startTurn('t2');

        $state->completeTurn('Bonjour.', $now);

        self::assertSame(0, $state->restarts);

        $state->startTurn('t3');
        $state->restartTurn();
        $state->reset();

        self::assertSame(0, $state->restarts);
    }

    private static function stateWaitingForVisitor(): ConversationState
    {
        $state = ConversationState::initial();
        $now = new \DateTimeImmutable(self::NOW);
        for ($i = 1; $i <= ConversationState::INITIAL_TURNS; ++$i) {
            $state->startTurn("t{$i}");
            $state->completeTurn('Réplique.', $now);
        }

        return $state;
    }

    private static function entry(string $id, Author $author): ConversationEntry
    {
        return new ConversationEntry($id, $author, $author->label(), "Texte {$id}", new \DateTimeImmutable(self::NOW));
    }
}
