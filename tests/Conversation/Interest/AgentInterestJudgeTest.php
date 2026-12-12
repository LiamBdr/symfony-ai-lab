<?php

namespace App\Tests\Conversation\Interest;

use App\Conversation\Interest\AgentInterestJudge;
use App\Conversation\Interest\InterestJudgmentFailedException;
use App\Conversation\Interest\InterestScore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\AgentInterface;
use Symfony\AI\Agent\Execution\Execution;
use Symfony\AI\Agent\Execution\Update\Result;
use Symfony\AI\Agent\InputNormalizer;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Message\MessageBag;
use Symfony\AI\Platform\Message\UserMessage;
use Symfony\AI\Platform\Result\ObjectResult;
use Symfony\AI\Platform\Result\ResultInterface;
use Symfony\AI\Platform\Result\TextResult;

final class AgentInterestJudgeTest extends TestCase
{
    private ?MessageBag $receivedInput = null;

    /** @var array<string, mixed> */
    private array $receivedOptions = [];

    public function testTheMessageIsJudgedWithAStructuredAnswer(): void
    {
        $judge = $this->judgeAnswering(static function (): \Generator {
            yield new Result(new ObjectResult(new InterestScore(3)));
        });

        self::assertSame(3, $judge->judge('Et la mort ?'));
        self::assertSame(InterestScore::class, $this->receivedOptions['response_format']);
        self::assertSame(0, $this->receivedOptions['temperature']);
        self::assertInstanceOf(MessageBag::class, $this->receivedInput);
        $message = $this->receivedInput->getMessages()[0];
        self::assertInstanceOf(UserMessage::class, $message);
        self::assertSame('Et la mort ?', $message->asText());
    }

    public function testAFailingAgentIsAJudgmentFailure(): void
    {
        $judge = $this->judgeAnswering(static function (): \Generator {
            yield from [];

            throw new RuntimeException('Ollama is unreachable.');
        });

        $this->expectException(InterestJudgmentFailedException::class);

        $judge->judge('Et la mort ?');
    }

    #[DataProvider('unexpectedAnswers')]
    public function testAnUnexpectedAnswerIsAJudgmentFailure(ResultInterface $answer): void
    {
        $judge = $this->judgeAnswering(static function () use ($answer): \Generator {
            yield new Result($answer);
        });

        $this->expectException(InterestJudgmentFailedException::class);

        $judge->judge('Et la mort ?');
    }

    /**
     * @return iterable<string, array{ResultInterface}>
     */
    public static function unexpectedAnswers(): iterable
    {
        yield 'plain text' => [new TextResult('2')];
        yield 'score out of range' => [new ObjectResult(new InterestScore(7))];
    }

    private function judgeAnswering(\Closure $updates): AgentInterestJudge
    {
        $recorder = function (MessageBag $input, array $options): void {
            $this->receivedInput = $input;
            $this->receivedOptions = $options;
        };

        return new AgentInterestJudge(new class($updates, $recorder) implements AgentInterface {
            public function __construct(
                private readonly \Closure $updates,
                private readonly \Closure $recorder,
            ) {
            }

            public function call(string|MessageBag|UserMessage $input, array $options = []): Execution
            {
                ($this->recorder)(InputNormalizer::toMessageBag($input), $options);

                return new Execution($this->updates);
            }

            public function getName(): string
            {
                return 'judge';
            }
        });
    }
}
