<?php

namespace App\Conversation\Generation;

use App\Conversation\Author;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\ExceptionInterface as AgentException;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

#[AsAlias(ReplyGenerator::class)]
final readonly class AgentReplyGenerator implements ReplyGenerator
{
    public function __construct(
        #[Autowire(service: 'ai.agent.alan')]
        private AgentInterface $alan,
        #[Autowire(service: 'ai.agent.ada')]
        private AgentInterface $ada,
    ) {
    }

    public function generate(Author $speaker, MessageBag $context): ReplyStream
    {
        $agent = match ($speaker) {
            Author::Alan => $this->alan,
            Author::Ada => $this->ada,
            Author::Visitor => throw new \LogicException('Visitors do not generate replies.'),
        };

        try {
            return new ExecutionReplyStream($agent->call($context, ['stream' => true, 'repeat_last_n' => 1024]));
        } catch (PlatformException|AgentException|HttpClientException $e) {
            throw new GenerationFailedException('The reply generation failed.', previous: $e);
        }
    }
}
