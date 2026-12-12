<?php

namespace App\Tests\Support;

use Symfony\Component\Mercure\Jwt\Grant;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;

final class RecordingTokenFactory implements TokenFactoryInterface
{
    /** @var list<Grant> */
    public array $grants = [];

    public function create(array $grants = [], array $additionalClaims = []): string
    {
        $this->grants = array_values($grants);

        return 'presence-token';
    }
}
