<?php

namespace App\Conversation;

final readonly class ConversationEntry
{
    public function __construct(
        public string $id,
        public Author $author,
        public string $label,
        public string $text,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    /**
     * @return array{id: string, author: string, label: string, text: string, createdAt: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'author' => $this->author->value,
            'label' => $this->label,
            'text' => $this->text,
            'createdAt' => $this->createdAt->format(\DATE_ATOM),
        ];
    }
}
