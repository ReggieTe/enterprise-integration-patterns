<?php

declare(strict_types=1);

namespace Eip\Retry;

/** An envelope for work that may be retried. Payloads stay plain arrays so they serialise to any queue. */
final class Message
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $id,
        public readonly string $type,
        public readonly array $payload,
        public readonly string $correlationId,
        public readonly int $attempts = 0,
    ) {
    }

    public function nextAttempt(): self
    {
        return new self($this->id, $this->type, $this->payload, $this->correlationId, $this->attempts + 1);
    }
}
