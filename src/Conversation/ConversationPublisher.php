<?php

namespace App\Conversation;

use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Update;

final readonly class ConversationPublisher
{
    public const string TOPIC = 'urn:symfony-ai-lab:conversation';

    public function __construct(
        private HubInterface $hub,
    ) {
    }

    public function visitor(int $epoch, ConversationEntry $entry): string
    {
        return $this->publish('visitor', ['epoch' => $epoch, 'entry' => $entry->toArray()]);
    }

    public function typing(int $epoch, CurrentTurn $turn): string
    {
        return $this->publish('typing', ['epoch' => $epoch, ...$turn->toArray()]);
    }

    public function message(int $epoch, ConversationEntry $entry): string
    {
        return $this->publish('message', ['epoch' => $epoch, 'entry' => $entry->toArray()]);
    }

    public function status(int $epoch, Status $status): string
    {
        return $this->publish('status', ['epoch' => $epoch, 'status' => $status->value]);
    }

    public function reset(int $epoch, string $requestedBy): string
    {
        return $this->publish('reset', ['epoch' => $epoch, 'requestedBy' => $requestedBy]);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function publish(string $type, array $data): string
    {
        return $this->hub->publish(new Update(self::TOPIC, json_encode($data, \JSON_THROW_ON_ERROR), type: $type));
    }
}
