<?php

declare(strict_types=1);

namespace Eip\Idempotency;

/** What the store said when a caller tried to reserve a key. */
final class Reservation
{
    public const ACQUIRED = 'acquired';
    public const IN_PROGRESS = 'in_progress';
    public const COMPLETED = 'completed';
    public const CONFLICT = 'conflict';

    /**
     * @param array<string, mixed>|null $result
     * @param string|null $token fencing token, only set when ACQUIRED: proves ownership on complete/release
     */
    private function __construct(
        public readonly string $status,
        public readonly ?array $result = null,
        public readonly ?string $token = null,
    ) {
    }

    public static function acquired(string $token): self
    {
        return new self(self::ACQUIRED, null, $token);
    }

    public static function inProgress(): self
    {
        return new self(self::IN_PROGRESS);
    }

    /** @param array<string, mixed> $result */
    public static function completed(array $result): self
    {
        return new self(self::COMPLETED, $result);
    }

    public static function conflict(): self
    {
        return new self(self::CONFLICT);
    }
}
