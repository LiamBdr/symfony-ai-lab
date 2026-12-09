<?php

namespace App\Tests\Conversation;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationPublisher;
use App\Conversation\CurrentTurn;
use App\Conversation\Status;
use App\Tests\Support\Payload;
use App\Tests\Support\RecordingHub;
use PHPUnit\Framework\TestCase;

final class ConversationPublisherTest extends TestCase
{
    private RecordingHub $hub;
    private ConversationPublisher $publisher;

    protected function setUp(): void
    {
        $this->hub = new RecordingHub();
        $this->publisher = new ConversationPublisher($this->hub);
    }

    public function testAVisitorMessageIsPublishedAsRawTextOnThePublicTopic(): void
    {
        $entry = new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', '<script>alert(1)</script>', new \DateTimeImmutable('2026-10-20 12:00:00'));

        $eventId = $this->publisher->visitor(2, $entry);

        $update = $this->hub->updates[0];
        self::assertSame('event-1', $eventId);
        self::assertSame([ConversationPublisher::TOPIC], $update->getTopics());
        self::assertSame('visitor', $update->getType());
        self::assertFalse($update->isPrivate());
        self::assertSame(2, Payload::get($this->hub->payload(0), 'epoch'));
        self::assertSame('<script>alert(1)</script>', Payload::get($this->hub->payload(0), 'entry.text'));
        self::assertSame('Visiteur 4F2A', Payload::get($this->hub->payload(0), 'entry.label'));
    }

    public function testTypingAnnouncesTheSpeaker(): void
    {
        $turn = new CurrentTurn('t1', Author::Alan);

        $this->publisher->typing(0, $turn);

        self::assertSame('typing', $this->hub->updates[0]->getType());
        self::assertSame(['epoch' => 0, 'speaker' => 'alan', 'label' => 'Alan'], $this->hub->payload(0));
    }

    public function testAReplyCarriesItsEntry(): void
    {
        $entry = new ConversationEntry('t1', Author::Ada, 'Ada', 'Merci !', new \DateTimeImmutable('2026-10-20 12:00:00'));

        $this->publisher->message(1, $entry);

        self::assertSame('message', $this->hub->updates[0]->getType());
        self::assertSame(['epoch', 'entry'], array_keys($this->hub->payload(0)));
        self::assertSame('Merci !', Payload::get($this->hub->payload(0), 'entry.text'));
    }

    public function testStatusAndResetEvents(): void
    {
        $this->publisher->status(3, Status::Unavailable);
        $this->publisher->reset(4, 'Visiteur 4F2A');

        self::assertSame(['status', 'reset'], $this->hub->types());
        self::assertSame(['epoch' => 3, 'status' => 'unavailable'], $this->hub->payload(0));
        self::assertSame(['epoch' => 4, 'requestedBy' => 'Visiteur 4F2A'], $this->hub->payload(1));
    }
}
