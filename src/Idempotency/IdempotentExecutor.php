<?php

declare(strict_types=1);

namespace Eip\Idempotency;

use Eip\Clock\Clock;

/**
 * Runs an operation at most once per idempotency key, and replays its stored result to duplicates.
 *
 * - First call: runs the operation and stores its result.
 * - Duplicate after completion: returns the stored result without running anything.
 * - Duplicate while the first is still running: IdempotencyConflict (callers answer 409 / retry later).
 * - Same key, different request: IdempotencyConflict (a client bug, never silently accepted).
 * - Operation throws: the key is released so a retry can run it again.
 * - Operation outlives its lease and another worker takes the key over: LeaseLost, and this
 *   worker's result is not recorded (fencing). Keep leases well above the operation's timeout.
 */
final class IdempotentExecutor
{
    public function __construct(
        private readonly IdempotencyStore $store,
        private readonly Clock $clock,
        private readonly int $leaseSeconds = 60,
    ) {
    }

    /**
     * @param callable(): array<string, mixed> $operation
     * @return array{result: array<string, mixed>, replayed: bool}
     */
    public function execute(string $key, string $fingerprint, callable $operation): array
    {
        $reservation = $this->store->reserve($key, $fingerprint, $this->clock->now(), $this->leaseSeconds);

        switch ($reservation->status) {
            case Reservation::COMPLETED:
                return ['result' => $reservation->result ?? [], 'replayed' => true];
            case Reservation::IN_PROGRESS:
                throw IdempotencyConflict::inProgress($key);
            case Reservation::CONFLICT:
                throw IdempotencyConflict::reused($key);
        }

        $token = (string) $reservation->token;
        try {
            $result = $operation();
        } catch (\Throwable $e) {
            $this->store->release($key, $token);
            throw $e;
        }
        $this->store->complete($key, $token, $result);

        return ['result' => $result, 'replayed' => false];
    }

    /** A stable fingerprint of a request body: key order in JSON objects does not matter. */
    public static function fingerprint(mixed $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }

        return array_map(self::canonical(...), $value);
    }
}
