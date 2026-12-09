<?php

namespace App\Tests\Support;

use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransportFactory;

final class PersistentInMemoryTransportFactory extends InMemoryTransportFactory
{
    public function reset(): void
    {
    }
}
