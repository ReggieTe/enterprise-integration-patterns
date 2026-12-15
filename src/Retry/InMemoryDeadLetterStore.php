<?php

declare(strict_types=1);

namespace Eip\Retry;

final class InMemoryDeadLetterStore implements DeadLetterStore
{
    /** @var array<string, DeadLetter> */
    private array $letters = [];

    public function put(DeadLetter $letter): void
    {
        $this->letters[$letter->message->id] = $letter;
    }

    public function all(): array
    {
        return array_values($this->letters);
    }

    public function take(string $messageId): ?DeadLetter
    {
        $letter = $this->letters[$messageId] ?? null;
        unset($this->letters[$messageId]);

        return $letter;
    }
}
