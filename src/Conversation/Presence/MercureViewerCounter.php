<?php

namespace App\Conversation\Presence;

use App\Conversation\ConversationPublisher;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

#[AsAlias(ViewerCounter::class)]
final readonly class MercureViewerCounter implements ViewerCounter
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private HubInterface $hub,
        #[Autowire(env: 'MERCURE_URL')]
        private string $hubUrl,
    ) {
    }

    public function count(): int
    {
        $factory = $this->hub->getFactory() ?? throw new PresenceUnavailableException('The Mercure hub cannot mint access tokens.');
        $suffix = '/subscriptions/exact/'.rawurlencode(ConversationPublisher::TOPIC);
        $path = parse_url($this->hubUrl, \PHP_URL_PATH);

        try {
            $response = $this->httpClient->request('GET', $this->hubUrl.$suffix, [
                'auth_bearer' => $factory->create([new Grant([Grant::ACTION_SUBSCRIBE], [(\is_string($path) ? $path : '').$suffix])]),
                'timeout' => 5,
            ]);

            if ($response->getStatusCode() === 404) {
                return 0;
            }

            $payload = $response->toArray();
        } catch (HttpClientException $e) {
            throw new PresenceUnavailableException('Unable to query the Mercure subscription API.', previous: $e);
        }

        if (!\is_array($payload['subscriptions'] ?? null)) {
            throw new PresenceUnavailableException('Unexpected response from the Mercure subscription API.');
        }

        return \count($payload['subscriptions']);
    }
}
