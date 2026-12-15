<?php

declare(strict_types=1);

namespace Eip\Outbox;

final class OutboxMessage
{
    public const PENDING = 'pending';
    public const PUBLISHED = 'published';
    public const PARKED = 'parked';

    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly string $id,
        public readonly int $sequence,
        public readonly string $aggregateId,
        public readonly string $type,
        public readonly array $payload,
        public readonly string $correlationId,
        public string $status = self::PENDING,
        public int $attempts = 0,
        public ?\DateTimeImmutable $nextAttemptAt = null,
        public ?string $lastError = null,
    ) {
    }
}
