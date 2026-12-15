<?php

declare(strict_types=1);

namespace Eip\Idempotency;

/**
 * Remembers which operations have run, keyed by an idempotency key.
 *
 * A production implementation needs `reserve` to be atomic, for example in PostgreSQL:
 *
 *   INSERT INTO idempotency_keys (key, fingerprint, status, lease_until)
 *   VALUES (:key, :fp, 'in_progress', :lease)
 *   ON CONFLICT (key) DO UPDATE SET lease_until = :lease, fingerprint = :fp
 *     WHERE idempotency_keys.status = 'in_progress' AND idempotency_keys.lease_until < now()
 *   RETURNING ...
 *
 * See docs/patterns.md. The in-memory store here has the same semantics for tests.
 */
interface IdempotencyStore
{
    /**
     * Try to claim the key. A claim whose lease has expired (its worker crashed) can be taken over.
     * The fingerprint is a hash of the request: the same key with a different request is a conflict.
     */
    public function reserve(string $key, string $fingerprint, \DateTimeImmutable $now, int $leaseSeconds): Reservation;

    /** @param array<string, mixed> $result stored and returned to every later caller with this key */
    public function complete(string $key, array $result): void;

    /** Give the key up after a failure, so a retry can run the operation again. */
    public function release(string $key): void;
}
