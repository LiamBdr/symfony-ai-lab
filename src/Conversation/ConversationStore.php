<?php

namespace App\Conversation;

use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

final readonly class ConversationStore
{
    private const string STATE_KEY = 'state';
    private const string CANCEL_KEY = 'cancel';
    private const int CANCEL_TTL_SECONDS = 600;
    private const string INTERRUPT_KEY = 'interrupt';
    private const int INTERRUPT_TTL_SECONDS = 120;

    public function __construct(
        #[Target('conversation.state')]
        private CacheItemPoolInterface $pool,
    ) {
    }

    public function load(): ConversationState
    {
        $item = $this->pool->getItem(self::STATE_KEY);
        $state = $item->isHit() ? $item->get() : null;

        return $state instanceof ConversationState ? $state : ConversationState::initial();
    }

    public function save(ConversationState $state): void
    {
        $this->persist($this->pool->getItem(self::STATE_KEY)->set($state));
    }

    public function requestCancel(int $epoch): void
    {
        $this->persist($this->pool->getItem(self::CANCEL_KEY)->set($epoch)->expiresAfter(self::CANCEL_TTL_SECONDS));
    }

    public function isCancelRequested(int $epoch): bool
    {
        $item = $this->pool->getItem(self::CANCEL_KEY);

        return $item->isHit() && $epoch === $item->get();
    }

    public function requestInterrupt(int $epoch, string $visitorEntryId): void
    {
        $this->persist($this->pool->getItem(self::INTERRUPT_KEY)->set([$epoch, $visitorEntryId])->expiresAfter(self::INTERRUPT_TTL_SECONDS));
    }

    public function pendingInterrupt(int $epoch): ?string
    {
        $item = $this->pool->getItem(self::INTERRUPT_KEY);
        $signal = $item->isHit() ? $item->get() : null;

        if (!\is_array($signal) || $epoch !== ($signal[0] ?? null) || !\is_string($signal[1] ?? null)) {
            return null;
        }

        return $signal[1];
    }

    public function clearInterrupt(): void
    {
        $this->pool->deleteItem(self::INTERRUPT_KEY);
    }

    private function persist(CacheItemInterface $item): void
    {
        if (!$this->pool->save($item)) {
            throw new \RuntimeException(\sprintf('Unable to persist the "%s" cache item.', $item->getKey()));
        }
    }
}
