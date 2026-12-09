<?php

namespace App\Tests\Conversation\Presence;

use App\Conversation\Presence\MercureViewerCounter;
use App\Conversation\Presence\PresenceUnavailableException;
use App\Tests\Support\RecordingHub;
use App\Tests\Support\RecordingTokenFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mercure\Jwt\Grant;

final class MercureViewerCounterTest extends TestCase
{
    private const string HUB_URL = 'http://php/.well-known/mercure';
    private const string SUBSCRIPTIONS_PATH = '/.well-known/mercure/subscriptions/exact/urn%3Asymfony-ai-lab%3Aconversation';

    public function testTheSubscribersOfTheConversationTopicAreCounted(): void
    {
        $factory = new RecordingTokenFactory();
        $client = new MockHttpClient(static function (string $method, string $url, array $options): MockResponse {
            self::assertSame('GET', $method);
            self::assertSame('http://php'.self::SUBSCRIPTIONS_PATH, $url);
            self::assertContains('Authorization: Bearer presence-token', $options['headers']);

            return new MockResponse(json_encode(['subscriptions' => [['id' => 'a'], ['id' => 'b']]], \JSON_THROW_ON_ERROR));
        });

        $count = new MercureViewerCounter($client, new RecordingHub($factory), self::HUB_URL)->count();

        self::assertSame(2, $count);
        self::assertSame([Grant::ACTION_SUBSCRIBE], $factory->grants[0]->actions);
        self::assertSame([self::SUBSCRIPTIONS_PATH], $factory->grants[0]->topics);
    }

    public function testAnUnknownCollectionMeansNobodyIsWatching(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 404]));

        self::assertSame(0, new MercureViewerCounter($client, new RecordingHub(new RecordingTokenFactory()), self::HUB_URL)->count());
    }

    public function testAHubFailureMakesThePresenceUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('', ['http_code' => 500]));

        $this->expectException(PresenceUnavailableException::class);

        new MercureViewerCounter($client, new RecordingHub(new RecordingTokenFactory()), self::HUB_URL)->count();
    }

    public function testAnUnexpectedPayloadMakesThePresenceUnavailable(): void
    {
        $client = new MockHttpClient(new MockResponse('{"foo": 1}'));

        $this->expectException(PresenceUnavailableException::class);

        new MercureViewerCounter($client, new RecordingHub(new RecordingTokenFactory()), self::HUB_URL)->count();
    }

    public function testAHubWithoutTokenFactoryMakesThePresenceUnavailable(): void
    {
        $this->expectException(PresenceUnavailableException::class);

        new MercureViewerCounter(new MockHttpClient(), new RecordingHub(), self::HUB_URL)->count();
    }
}
