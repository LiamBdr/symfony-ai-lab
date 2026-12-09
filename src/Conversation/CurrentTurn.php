<?php

namespace App\Conversation;

final readonly class CurrentTurn
{
    public function __construct(
        public string $id,
        public Author $speaker,
    ) {
    }

    /**
     * @return array{speaker: string, label: string}
     */
    public function toArray(): array
    {
        return [
            'speaker' => $this->speaker->value,
            'label' => $this->speaker->label(),
        ];
    }
}
