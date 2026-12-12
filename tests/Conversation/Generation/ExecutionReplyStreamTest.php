<?php

namespace App\Tests\Conversation\Generation;

use App\Conversation\Generation\ExecutionReplyStream;
use App\Conversation\Generation\GenerationFailedException;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Progress;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\TextResult;

final class ExecutionReplyStreamTest extends TestCase
{
    public function testTheStreamedTextDeltasAreYielded(): void
    {
        $stream = new ExecutionReplyStream(self::execution(static function (): \Generator {
            yield new Progress('delta', '', new TextDelta('Bon'));
            yield new Progress('delta', '', new TextDelta('jour'));
            yield new Result(new TextResult('Bonjour'));
        }));

        self::assertSame(['Bon', 'jour'], iterator_to_array($stream->chunks(), false));
    }

    public function testAPlatformFailureBecomesAGenerationFailure(): void
    {
        $stream = new ExecutionReplyStream(self::execution(static function (): \Generator {
            yield new Progress('delta', '', new TextDelta('Bon'));

            throw new RuntimeException('Ollama is unreachable.');
        }));

        $this->expectException(GenerationFailedException::class);

        iterator_to_array($stream->chunks(), false);
    }

    private static function execution(\Closure $updates): Execution
    {
        return new Execution(static fn (): \Generator => $updates(), true);
    }
}
