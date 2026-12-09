<?php

namespace App\Tests\Support;

use Symfony\Component\Mercure\Exception\RuntimeException;
use Symfony\Component\Mercure\HubInterface;
use Symfony\Component\Mercure\Jwt\TokenFactoryInterface;
use Symfony\Component\Mercure\ProtocolVersion;
use Symfony\Component\Mercure\Update;

final class RecordingHub implements HubInterface
{
    /** @var list<Update> */
    public array $updates = [];

    private bool $failing = false;

    public function __construct(
        private readonly ?TokenFactoryInterface $factory = null,
    ) {
    }

    public function failPublications(): void
    {
        $this->failing = true;
    }

    public function getPublicUrl(): string
    {
        return 'https://localhost/.well-known/mercure';
    }

    public function getFactory(): ?TokenFactoryInterface
    {
        return $this->factory;
    }

    public function publish(Update $update): string
    {
        if ($this->failing) {
            throw new RuntimeException('The Mercure hub is unreachable.');
        }

        $this->updates[] = $update;

        return 'event-'.\count($this->updates);
    }

    public function getProtocolVersion(): ProtocolVersion
    {
        return ProtocolVersion::V1;
    }

    public function getCookieName(): string
    {
        return ProtocolVersion::V1->getDefaultCookieName();
    }

    /**
     * @return list<string>
     */
    public function types(): array
    {
        return array_map(static fn (Update $update): string => (string) $update->getType(), $this->updates);
    }

    /**
     * @return array<string, mixed>
     */
    public function payload(int $index): array
    {
        /** @var array<string, mixed> $data */
        $data = json_decode($this->updates[$index]->getData(), true, flags: \JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public function lastPayload(string $type): array
    {
        $indexes = array_keys($this->types(), $type, true);
        \assert([] !== $indexes);

        return $this->payload($indexes[array_key_last($indexes)]);
    }
}
