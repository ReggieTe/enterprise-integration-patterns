<?php

declare(strict_types=1);

namespace Eip\Retry;

final class Outcome
{
    public const DELIVERED = 'delivered';
    public const RETRY_SCHEDULED = 'retry_scheduled';
    public const DEAD_LETTERED = 'dead_lettered';

    /** @param array<string, mixed> $result */
    private function __construct(
        public readonly string $status,
        public readonly Message $message,
        public readonly ?\DateTimeImmutable $retryAt = null,
        public readonly array $result = [],
    ) {
    }

    /** @param array<string, mixed> $result */
    public static function delivered(Message $message, array $result): self
    {
        return new self(self::DELIVERED, $message, null, $result);
    }

    public static function retryAt(Message $message, \DateTimeImmutable $at): self
    {
        return new self(self::RETRY_SCHEDULED, $message, $at);
    }

    public static function deadLettered(Message $message): self
    {
        return new self(self::DEAD_LETTERED, $message);
    }
}
