<?php

namespace App\Dto;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class VisitorMessageInput
{
    public const int MAX_LENGTH = 200;

    public function __construct(
        #[Assert\NotBlank(normalizer: 'trim')]
        #[Assert\Length(max: self::MAX_LENGTH, normalizer: 'trim')]
        public string $message,
    ) {
    }
}
