<?php

namespace App\Tests\Controller;

use App\Conversation\Author;
use App\Conversation\ConversationEntry;
use App\Conversation\ConversationState;
use App\Conversation\ConversationStore;
use App\Conversation\Message\PostVisitorMessage;
use App\Conversation\Message\ResetConversation;
use App\Conversation\Message\RunTurn;
use App\Conversation\VisitorIdentity;
use App\Dto\VisitorMessageInput;
use App\Tests\Support\RecordingHub;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class ConversationControllerTest extends WebTestCase
{
    private const string VISITOR_ID = '0123456789abcdef0123456789abcdef';
    private const array JSON_SERVER = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
    private const array CSRF_SERVER = ['HTTP_X_CSRF_TOKEN' => 'csrf-token', 'HTTP_ORIGIN' => 'http://localhost'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
    }

    public function testTheHomePageRendersTheConversationSnapshot(): void
    {
        $state = ConversationState::initial();
        $state->append(new ConversationEntry('a1', Author::Alan, 'Alan', 'Bonjour à tous.', new \DateTimeImmutable()));
        $state->append(new ConversationEntry('v1', Author::Visitor, 'Visiteur 4F2A', '<script>alert(1)</script>', new \DateTimeImmutable()));
        $state->advance(new \DateTimeImmutable());
        $this->store()->save($state);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-entry-id="a1"] [data-role="text"]', 'Bonjour à tous.');
        self::assertSelectorTextContains('[data-entry-id="v1"] [data-role="text"]', '<script>alert(1)</script>');
        self::assertStringNotContainsString('<script>alert(1)</script>', (string) $this->client->getResponse()->getContent());
        self::assertSelectorExists('[data-conversation-target="typing"].hidden');
        self::assertSelectorExists('[data-controller="chat-loader"][data-chat-loader-active-value="false"]');
        self::assertResponseHasCookie(VisitorIdentity::COOKIE);
        self::assertSelectorExists(\sprintf('textarea[maxlength="%d"]', VisitorMessageInput::MAX_LENGTH));
        self::assertSame([], $this->sent('conversation_turns'));
    }

    public function testATurnInProgressShowsWhoIsTyping(): void
    {
        $state = ConversationState::initial();
        $state->startTurn('t1');
        $state->advance(new \DateTimeImmutable());
        $this->store()->save($state);

        $this->client->request('GET', '/');

        self::assertSelectorTextContains('[data-conversation-target="typing"]', 'Ada écrit…');
        self::assertSelectorNotExists('[data-conversation-target="typing"].hidden');
        self::assertSelectorExists('[data-controller="chat-loader"][data-chat-loader-active-value="true"]');
        self::assertSelectorNotExists('[data-entry-id="t1"]');
    }

    public function testThePageRendersOfflineWhenTheStateCannotBeLoaded(): void
    {
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willThrowException(new \RuntimeException('Connection refused'));
        static::getContainer()->set(ConversationStore::class, new ConversationStore($pool));

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-conversation-target="status"]', 'Conversation momentanément indisponible');
        self::assertStringContainsString('data-conversation-status-value="offline"', (string) $this->client->getResponse()->getContent());
        self::assertSame([], $this->sent('conversation_turns'));
    }

    public function testAStaleConversationIsRelaunched(): void
    {
        $this->client->request('GET', '/');

        $sent = $this->sent('conversation_turns');
        self::assertCount(1, $sent);
        self::assertEquals(new RunTurn(0, 0), $sent[0]->getMessage());
    }

    public function testAKnownVisitorKeepsTheirIdentity(): void
    {
        $this->client->getCookieJar()->set(new Cookie(VisitorIdentity::COOKIE, self::VISITOR_ID));

        $this->client->request('GET', '/');

        self::assertResponseNotHasCookie(VisitorIdentity::COOKIE);
    }

    public function testAnInterventionIsQueuedAndBroadcast(): void
    {
        $this->postMessage('Bonjour les agents');

        self::assertResponseStatusCodeSame(202);
        $sent = $this->sent('conversation_control');
        self::assertCount(1, $sent);
        $message = $sent[0]->getMessage();
        self::assertInstanceOf(PostVisitorMessage::class, $message);
        self::assertSame('Bonjour les agents', $message->entry->text);
        self::assertSame(VisitorIdentity::label(self::VISITOR_ID), $message->entry->label);
        self::assertSame(['visitor'], $this->hub()->types());
    }

    public function testAnInterventionWithoutCsrfTokenIsRejected(): void
    {
        $this->postMessage('Bonjour', withCsrf: false);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sent('conversation_control'));
    }

    #[DataProvider('invalidMessages')]
    public function testAnInvalidInterventionIsRejected(string $message): void
    {
        $this->postMessage($message);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->sent('conversation_control'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidMessages(): iterable
    {
        yield 'blank' => ['   '];
        yield 'too long' => [str_repeat('é', VisitorMessageInput::MAX_LENGTH + 1)];
    }

    public function testAnInterventionOfExactlyTheMaximumLengthIsAccepted(): void
    {
        $this->postMessage(str_repeat('é', VisitorMessageInput::MAX_LENGTH));

        self::assertResponseStatusCodeSame(202);
    }

    public function testAnInterventionWithoutVisitorIdentityIsRejected(): void
    {
        $this->postMessage('Bonjour', withVisitor: false);

        self::assertResponseStatusCodeSame(400);
    }

    public function testAVisitorCanOnlyInterveneOnceEveryThirtySeconds(): void
    {
        $this->postMessage('Premier');
        $this->postMessage('Second');

        self::assertResponseStatusCodeSame(429);
        $retryAfter = (int) $this->client->getResponse()->headers->get('Retry-After');
        self::assertGreaterThan(0, $retryAfter);
        self::assertLessThanOrEqual(31, $retryAfter);
        self::assertCount(1, $this->sent('conversation_control'));
    }

    public function testTooManyPendingInterventionsAreRejected(): void
    {
        $state = ConversationState::initial();
        for ($i = 1; $i <= 5; ++$i) {
            $state->append(new ConversationEntry("v{$i}", Author::Visitor, 'Visiteur 4F2A', 'Hé !', new \DateTimeImmutable()));
        }
        $this->store()->save($state);

        $this->postMessage('Encore moi');

        self::assertResponseStatusCodeSame(429);
        self::assertSame([], $this->sent('conversation_control'));
    }

    public function testAnInterventionSignalsTheTurnInProgress(): void
    {
        $this->postMessage('Bonjour');

        $message = $this->sent('conversation_control')[0]->getMessage();
        self::assertInstanceOf(PostVisitorMessage::class, $message);
        self::assertSame($message->entry->id, $this->store()->pendingInterrupt(0));
    }

    public function testAnInterventionIsAcceptedEvenIfTheInterruptionCannotBeSignalled(): void
    {
        $item = $this->createStub(CacheItemInterface::class);
        $item->method('set')->willReturnSelf();
        $item->method('expiresAfter')->willReturnSelf();
        $item->method('getKey')->willReturn('interrupt');
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willReturn($item);
        $pool->method('save')->willReturn(false);
        static::getContainer()->set(ConversationStore::class, new ConversationStore($pool));

        $this->postMessage('Bonjour');

        self::assertResponseStatusCodeSame(202);
        self::assertCount(1, $this->sent('conversation_control'));
    }

    public function testAnInterventionIsAcceptedEvenIfTheHubIsDown(): void
    {
        $this->hub()->failPublications();

        $this->postMessage('Bonjour');

        self::assertResponseStatusCodeSame(202);
        self::assertCount(1, $this->sent('conversation_control'));
    }

    public function testAnInterventionIsRejectedWhenTheInfrastructureIsDown(): void
    {
        $pool = $this->createStub(CacheItemPoolInterface::class);
        $pool->method('getItem')->willThrowException(new \RedisException('Connection lost'));
        static::getContainer()->set(ConversationStore::class, new ConversationStore($pool));

        $this->postMessage('Bonjour');

        self::assertResponseStatusCodeSame(503);
        self::assertSame(['error' => 'Service momentanément indisponible.'], json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR));
        self::assertSame([], $this->sent('conversation_control'));
        self::assertSame([], $this->hub()->updates);
    }

    public function testAResetIsRejectedWhenTheQueueIsDown(): void
    {
        static::getContainer()->set(MessageBusInterface::class, new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new TransportException('Connection lost');
            }
        });

        $this->postReset();

        self::assertResponseStatusCodeSame(503);
        self::assertFalse($this->store()->isCancelRequested(0));
    }

    public function testAResetIsQueuedAndCancelsTheTurnInProgress(): void
    {
        $this->postReset();

        self::assertResponseStatusCodeSame(202);
        $message = $this->sent('conversation_control')[0]->getMessage();
        self::assertInstanceOf(ResetConversation::class, $message);
        self::assertSame(VisitorIdentity::label(self::VISITOR_ID), $message->requestedBy);
        self::assertTrue($this->store()->isCancelRequested(0));
    }

    public function testTheConversationCanOnlyBeResetOnceEveryFiveMinutes(): void
    {
        $this->postReset();
        $this->postReset();

        self::assertResponseStatusCodeSame(429);
        self::assertCount(1, $this->sent('conversation_control'));
    }

    private function postMessage(string $message, bool $withCsrf = true, bool $withVisitor = true): void
    {
        if ($withVisitor) {
            $this->client->getCookieJar()->set(new Cookie(VisitorIdentity::COOKIE, self::VISITOR_ID));
        }

        $server = $withCsrf ? [...self::JSON_SERVER, ...self::CSRF_SERVER] : self::JSON_SERVER;
        $this->client->request('POST', '/conversation/messages', server: $server, content: json_encode(['message' => $message], \JSON_THROW_ON_ERROR));
    }

    private function postReset(): void
    {
        $this->client->getCookieJar()->set(new Cookie(VisitorIdentity::COOKIE, self::VISITOR_ID));
        $this->client->request('POST', '/conversation/reset', server: [...self::JSON_SERVER, ...self::CSRF_SERVER], content: '{}');
    }

    /**
     * @return list<Envelope>
     */
    private function sent(string $transport): array
    {
        $service = static::getContainer()->get('messenger.transport.'.$transport);
        self::assertInstanceOf(InMemoryTransport::class, $service);

        return array_values($service->getSent());
    }

    private function store(): ConversationStore
    {
        $store = static::getContainer()->get(ConversationStore::class);
        self::assertInstanceOf(ConversationStore::class, $store);

        return $store;
    }

    private function hub(): RecordingHub
    {
        $hub = static::getContainer()->get(RecordingHub::class);
        self::assertInstanceOf(RecordingHub::class, $hub);

        return $hub;
    }
}
