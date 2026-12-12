<?php

namespace App\Conversation\Interest;

use Symfony\AI\Platform\Contract\JsonSchema\Attribute\Schema;

final readonly class InterestScore
{
    public function __construct(
        #[Schema(enum: [1, 2, 3])]
        public int $score,
    ) {
    }
}
