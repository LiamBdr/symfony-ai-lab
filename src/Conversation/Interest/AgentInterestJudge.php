<?php

namespace App\Conversation\Interest;

use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Exception\ExceptionInterface as AgentException;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\AI\Platform\Message\Message;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

#[AsAlias(InterestJudge::class)]
final readonly class AgentInterestJudge implements InterestJudge
{
    public function __construct(
        #[Autowire(service: 'ai.agent.judge')]
        private AgentInterface $agent,
    ) {
    }

    public function judge(string $message): int
    {
        try {
            $answer = $this->agent->call(new MessageBag(Message::ofUser($message)), [
                'response_format' => InterestScore::class,
                'temperature' => 0,
                'num_predict' => 20,
            ])->getContent();
        } catch (PlatformException|AgentException|HttpClientException $e) {
            throw new InterestJudgmentFailedException('The interest judgment failed.', previous: $e);
        }

        if (!$answer instanceof InterestScore || !\in_array($answer->score, [1, 2, 3], true)) {
            throw new InterestJudgmentFailedException('The interest judgment returned an unexpected answer.');
        }

        return $answer->score;
    }
}
