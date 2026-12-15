<?php

declare(strict_types=1);

namespace Eip\Idempotency;

/** The key is in use by a request that is still running, or was used for a different request. */
final class IdempotencyConflict extends \RuntimeException
{
    private function __construct(string $message, public readonly bool $inProgress)
    {
        parent::__construct($message);
    }

    public static function inProgress(string $key): self
    {
        return new self("Request with idempotency key {$key} is still in progress.", true);
    }

    public static function reused(string $key): self
    {
        return new self("Idempotency key {$key} was already used for a different request.", false);
    }
}
