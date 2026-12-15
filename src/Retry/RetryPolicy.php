<?php

declare(strict_types=1);

namespace Eip\Retry;

/**
 * Exponential backoff with full jitter: delay = random(0, min(cap, base * 2^(attempt-1))).
 * Jitter spreads retries out, so a recovering ERP is not hit by every worker at the same second.
 */
final class RetryPolicy
{
    /** @var \Closure(int, int): int */
    private \Closure $random;

    /** @param (callable(int, int): int)|null $random injectable for deterministic tests */
    public function __construct(
        public readonly int $maxAttempts = 6,
        private readonly int $baseDelaySeconds = 2,
        private readonly int $maxDelaySeconds = 900,
        ?callable $random = null,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }
        $this->random = $random !== null ? \Closure::fromCallable($random) : random_int(...);
    }

    public function shouldRetry(int $attemptsMade): bool
    {
        return $attemptsMade < $this->maxAttempts;
    }

    /** Seconds to wait before the next attempt, after $attemptsMade attempts have failed. */
    public function delayFor(int $attemptsMade): int
    {
        $ceiling = min($this->maxDelaySeconds, $this->baseDelaySeconds * (2 ** max(0, $attemptsMade - 1)));

        return ($this->random)(0, (int) $ceiling);
    }
}
