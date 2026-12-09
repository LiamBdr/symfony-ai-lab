<?php

namespace App\Conversation\Generation;

use Symfony\AI\Agent\Exception\ExceptionInterface as AgentException;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Platform\Exception\ExceptionInterface as PlatformException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;

final readonly class ExecutionReplyStream implements ReplyStream
{
    public function __construct(
        private Execution $execution,
    ) {
    }

    public function chunks(): iterable
    {
        try {
            foreach ($this->execution->asTextStream() as $delta) {
                yield (string) $delta;
            }
        } catch (PlatformException|AgentException|HttpClientException $e) {
            throw new GenerationFailedException('The reply generation failed.', previous: $e);
        }
    }

    public function cancel(): void
    {
        $this->execution->cancel();
    }
}
