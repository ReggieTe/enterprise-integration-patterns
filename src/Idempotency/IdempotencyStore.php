<?php

declare(strict_types=1);

namespace Eip\Idempotency;

/**
 * Remembers which operations have run, keyed by an idempotency key.
 *
 * Every successful reservation gets a new fencing token. `complete` and `release` must present it,
 * so a worker whose lease expired (and whose key was taken over) can't overwrite the new owner's
 * record. A production implementation does this atomically, for example in PostgreSQL:
 *
 *   -- reserve (returns a row only if this caller now owns the key)
 *   INSERT INTO idempotency_keys (key, fingerprint, status, token, lease_until)
 *   VALUES (:key, :fp, 'in_progress', :token, :lease)
 *   ON CONFLICT (key) DO UPDATE SET token = EXCLUDED.token, lease_until = EXCLUDED.lease_until
 *     WHERE idempotency_keys.status = 'in_progress'
 *       AND idempotency_keys.fingerprint = EXCLUDED.fingerprint
 *       AND idempotency_keys.lease_until < now()
 *   RETURNING token;
 *
 *   -- complete (0 rows updated = lease lost)
 *   UPDATE idempotency_keys SET status = 'completed', result = :result
 *    WHERE key = :key AND token = :token AND status = 'in_progress';
 *
 * See docs/patterns.md. The in-memory store here has the same semantics for tests.
 */
interface IdempotencyStore
{
    /**
     * Try to claim the key. A claim whose lease has expired (its worker crashed or stalled) can be
     * taken over, which issues a new token. The fingerprint is a hash of the request: the same key
     * with a different request is a conflict.
     */
    public function reserve(string $key, string $fingerprint, \DateTimeImmutable $now, int $leaseSeconds): Reservation;

    /**
     * @param array<string, mixed> $result stored and returned to every later caller with this key
     * @throws LeaseLost if $token no longer owns the key
     */
    public function complete(string $key, string $token, array $result): void;

    /** Give the key up after a failure, so a retry can run the operation again. No-op if $token no longer owns it. */
    public function release(string $key, string $token): void;
}
