<?php

declare(strict_types=1);

namespace Eip\Idempotency;

final class InMemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, array{fingerprint: string, status: string, lease_until: int, result: array<string, mixed>|null}> */
    private array $rows = [];

    public function reserve(string $key, string $fingerprint, \DateTimeImmutable $now, int $leaseSeconds): Reservation
    {
        $row = $this->rows[$key] ?? null;
        $leaseUntil = $now->getTimestamp() + $leaseSeconds;

        if ($row === null) {
            $this->rows[$key] = ['fingerprint' => $fingerprint, 'status' => 'in_progress', 'lease_until' => $leaseUntil, 'result' => null];

            return Reservation::acquired();
        }
        if (!hash_equals($row['fingerprint'], $fingerprint)) {
            return Reservation::conflict();
        }
        if ($row['status'] === 'completed') {
            return Reservation::completed($row['result'] ?? []);
        }
        if ($row['lease_until'] < $now->getTimestamp()) {
            $this->rows[$key]['lease_until'] = $leaseUntil;

            return Reservation::acquired();
        }

        return Reservation::inProgress();
    }

    public function complete(string $key, array $result): void
    {
        if (!isset($this->rows[$key])) {
            throw new \LogicException("Cannot complete unreserved key {$key}.");
        }
        $this->rows[$key]['status'] = 'completed';
        $this->rows[$key]['result'] = $result;
    }

    public function release(string $key): void
    {
        if (($this->rows[$key]['status'] ?? null) === 'in_progress') {
            unset($this->rows[$key]);
        }
    }
}
