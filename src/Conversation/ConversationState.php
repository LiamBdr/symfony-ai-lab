<?php

namespace App\Conversation;

final class ConversationState
{
    public const int DISPLAY_WINDOW = 25;
    public const int INITIAL_TURNS = 4;
    public const int MAX_RESTARTS = 2;

    public private(set) int $epoch = 0;
    public private(set) int $tick = 0;
    public private(set) Status $status = Status::Paused;
    public private(set) Author $nextSpeaker = Author::Ada;
    /** @var list<ConversationEntry> */
    public private(set) array $messages = [];
    public private(set) ?CurrentTurn $current = null;
    public private(set) int $consecutiveFailures = 0;
    public private(set) int $autonomousTurns = 0;
    public private(set) int $autonomousBudget = self::INITIAL_TURNS;
    public private(set) int $restarts = 0;
    public private(set) ?string $lastEventId = null;

    public function __construct(
        public private(set) \DateTimeImmutable $updatedAt,
    ) {
    }

    public static function initial(): self
    {
        return new self(new \DateTimeImmutable('@0'));
    }

    public function isAt(int $epoch, int $tick): bool
    {
        return $this->epoch === $epoch && $this->tick === $tick;
    }

    public function isStale(\DateTimeImmutable $now, int $seconds): bool
    {
        return $this->updatedAt < $now->sub(new \DateInterval(\sprintf('PT%dS', $seconds)));
    }

    public function advance(\DateTimeImmutable $now): void
    {
        ++$this->tick;
        $this->updatedAt = $now;
    }

    public function changeStatus(Status $status): bool
    {
        if ($this->status === $status) {
            return false;
        }

        $this->status = $status;

        return true;
    }

    public function append(ConversationEntry $entry): void
    {
        $this->messages = \array_slice([...$this->messages, $entry], -self::DISPLAY_WINDOW);
        if (!$entry->author->isAgent()) {
            $this->autonomousTurns = 0;
        }
    }

    public function contains(string $entryId): bool
    {
        foreach ($this->messages as $entry) {
            if ($entry->id === $entryId) {
                return true;
            }
        }

        return false;
    }

    public function grantTurns(int $turns): void
    {
        $this->autonomousBudget = $turns;
    }

    public function isWaitingForVisitor(): bool
    {
        return $this->autonomousTurns >= $this->autonomousBudget;
    }

    /**
     * @return list<string>
     */
    public function pendingVisitorIds(): array
    {
        return array_column($this->trailingVisitorEntries(), 'id');
    }

    /**
     * @return list<string>
     */
    public function waitingVisitorLabels(): array
    {
        return array_values(array_unique(array_column($this->trailingVisitorEntries(), 'label')));
    }

    public function giveFloorTo(Author $agent): void
    {
        $this->nextSpeaker = $agent;
    }

    public function startTurn(string $turnId): CurrentTurn
    {
        return $this->current = new CurrentTurn($turnId, $this->nextSpeaker);
    }

    public function completeTurn(string $text, \DateTimeImmutable $now): ConversationEntry
    {
        if ($this->current === null) {
            throw new \LogicException('No turn is in progress.');
        }

        $speaker = $this->current->speaker;
        $entry = new ConversationEntry($this->current->id, $speaker, $speaker->label(), $text, $now);
        $this->append($entry);
        $this->nextSpeaker = $speaker->partner();
        $this->current = null;
        $this->consecutiveFailures = 0;
        $this->restarts = 0;
        ++$this->autonomousTurns;

        return $entry;
    }

    public function abortTurn(): void
    {
        $this->current = null;
    }

    public function canRestart(): bool
    {
        return $this->restarts < self::MAX_RESTARTS;
    }

    public function restartTurn(): void
    {
        $this->current = null;
        ++$this->restarts;
    }

    public function recordFailure(): int
    {
        $this->current = null;

        return ++$this->consecutiveFailures;
    }

    public function reset(): void
    {
        ++$this->epoch;
        $this->messages = [];
        $this->current = null;
        $this->consecutiveFailures = 0;
        $this->autonomousTurns = 0;
        $this->restarts = 0;
        $this->nextSpeaker = Author::Ada;
    }

    public function recordEvent(string $eventId): void
    {
        $this->lastEventId = $eventId;
    }

    /**
     * @return list<ConversationEntry>
     */
    private function trailingVisitorEntries(): array
    {
        $entries = [];
        foreach (array_reverse($this->messages) as $entry) {
            if ($entry->author->isAgent()) {
                break;
            }

            $entries[] = $entry;
        }

        return array_reverse($entries);
    }
}
