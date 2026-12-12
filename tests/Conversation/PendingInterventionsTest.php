<?php

namespace App\Tests\Conversation;

use App\Conversation\ConversationState;
use App\Conversation\PendingInterventions;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

final class PendingInterventionsTest extends TestCase
{
    public function testTheTransportIsClosedWhenCountingFailsSoThatItCanReconnect(): void
    {
        $transport = new class implements TransportInterface, MessageCountAwareInterface, CloseableTransportInterface {
            public bool $closed = false;

            public function get(): iterable
            {
                return [];
            }

            public function ack(Envelope $envelope): void
            {
            }

            public function reject(Envelope $envelope): void
            {
            }

            public function send(Envelope $envelope): Envelope
            {
                return $envelope;
            }

            public function getMessageCount(): int
            {
                throw new \RedisException('Connection lost');
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $pending = new PendingInterventions($transport);

        try {
            $pending->count(ConversationState::initial());
            self::fail('The failure must be propagated.');
        } catch (\RedisException) {
            self::assertTrue($transport->closed);
        }
    }
}
