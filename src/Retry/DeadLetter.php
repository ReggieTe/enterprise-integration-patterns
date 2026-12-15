<?php

declare(strict_types=1);

namespace Eip\Retry;

final class DeadLetter
{
    public function __construct(
        public readonly Message $message,
        public readonly string $reason,
        public readonly string $lastError,
        public readonly \DateTimeImmutable $failedAt,
    ) {
    }
}
