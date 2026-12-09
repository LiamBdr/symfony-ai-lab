<?php

namespace App\Tests\Conversation;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class ConversationStoreTest extends TestCase
{
    public function testTheInitialStateIsReturnedWhenNothingIsStored(): void
    {
        $state = new ConversationStore(new ArrayAdapter())->load();

        self::assertSame(0, $state->tick);
        self::assertSame([], $state->messages);
    }

    public function testASavedStateIsLoadedBack(): void
    {
        $store = new ConversationStore(new ArrayAdapter());
        $now = new \DateTimeImmutable('2026-10-20 12:00:00');
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', 'Salut', $now));
        $state->advance($now);
        $state->recordEvent('urn:uuid:event-1');

        $store->save($state);
        $loaded = $store->load();

        self::assertNotSame($state, $loaded);
        self::assertSame(1, $loaded->tick);
        self::assertSame('Salut', $loaded->messages[0]->text);
        self::assertSame(Author::Visitor, $loaded->messages[0]->author);
        self::assertSame('urn:uuid:event-1', $loaded->lastEventId);
    }

    public function testACancellationTargetsASingleEpoch(): void
    {
        $store = new ConversationStore(new ArrayAdapter());

        self::assertFalse($store->isCancelRequested(0));

        $store->requestCancel(0);

        self::assertTrue($store->isCancelRequested(0));
        self::assertFalse($store->isCancelRequested(1));
    }

    public function testAnInterruptTargetsASingleEpochAndCanBeCleared(): void
    {
        $store = new ConversationStore(new ArrayAdapter());

        self::assertNull($store->pendingInterrupt(0));

        $store->requestInterrupt(0, 'v1');

        self::assertSame('v1', $store->pendingInterrupt(0));
        self::assertNull($store->pendingInterrupt(1));

        $store->requestInterrupt(0, 'v2');

        self::assertSame('v2', $store->pendingInterrupt(0));

        $store->clearInterrupt();

        self::assertNull($store->pendingInterrupt(0));
    }

    public function testAFailedSaveThrows(): void
    {
        $store = new ConversationStore($this->failingPool());

        $this->expectException(\RuntimeException::class);

        $store->save(ConversationState::initial());
    }

    private function failingPool(): CacheItemPoolInterface
    {
        $item = $this->createStub(CacheItemInterface::class);
        $item->method('set')->willReturnSelf();
        $item->method('getKey')->willReturn('state');

        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->method('save')->willReturn(false);

        return $pool;
    }
}
