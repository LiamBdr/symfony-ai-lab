<?php

namespace App\Tests\Agent;

use App\Agent\OllamaDefaultOptionsProcessor;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Agent\Input;
use Symfony\AI\Platform\Message\MessageBag;

final class OllamaDefaultOptionsProcessorTest extends TestCase
{
    public function testCallerOptionsWin(): void
    {
        $input = new Input('qwen3.5:2b', new MessageBag(), ['temperature' => 0.9]);

        new OllamaDefaultOptionsProcessor()->processInput($input);

        self::assertSame(0.9, $input->getOptions()['temperature']);
    }
}
