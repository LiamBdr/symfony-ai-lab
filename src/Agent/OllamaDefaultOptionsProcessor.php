<?php

namespace App\Agent;

use Symfony\AI\Agent\Input;
use Symfony\AI\Agent\InputProcessorInterface;

final class OllamaDefaultOptionsProcessor implements InputProcessorInterface
{
    public function processInput(Input $input): void
    {
        $input->setOptions([
            'think' => false,
            'num_predict' => 60,
            'num_thread' => 3,
            'temperature' => 0.7,
            'top_p' => 0.8,
            ...$input->getOptions(),
        ]);
    }
}
