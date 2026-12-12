<?php

namespace App\Conversation;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Transport\CloseableTransportInterface;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Component\Messenger\Transport\TransportInterface;

final readonly class PendingInterventions
{
    public function __construct(
        #[Autowire(service: 'messenger.transport.conversation_control')]
        private TransportInterface $controlTransport,
    ) {
    }

    public function count(ConversationState $state): int
    {
        try {
            $queued = $this->controlTransport instanceof MessageCountAwareInterface ? $this->controlTransport->getMessageCount() : 0;
        } catch (\RedisException $e) {
            if ($this->controlTransport instanceof CloseableTransportInterface) {
                $this->controlTransport->close();
            }

            throw $e;
        }

        return $queued + \count($state->pendingVisitorIds());
    }
}
