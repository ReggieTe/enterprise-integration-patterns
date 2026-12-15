<?php

declare(strict_types=1);

namespace Eip\Idempotency;

final class InMemoryIdempotencyStore implements IdempotencyStore
{
    /** @var array<string, array{fingerprint: string, status: string, token: string, lease_until: int, result: array<string, mixed>|null}> */
    private array $rows = [];

    public function reserve(string $key, string $fingerprint, \DateTimeImmutable $now, int $leaseSeconds): Reservation
    {
        $row = $this->rows[$key] ?? null;
        $leaseUntil = $now->getTimestamp() + $leaseSeconds;

        if ($row === null) {
            $token = self::token();
            $this->rows[$key] = ['fingerprint' => $fingerprint, 'status' => 'in_progress', 'token' => $token, 'lease_until' => $leaseUntil, 'result' => null];

            return Reservation::acquired($token);
        }
        if (!hash_equals($row['fingerprint'], $fingerprint)) {
            return Reservation::conflict();
        }
        if ($row['status'] === 'completed') {
            return Reservation::completed($row['result'] ?? []);
        }
        if ($row['lease_until'] < $now->getTimestamp()) {
            $token = self::token();
            $this->rows[$key]['token'] = $token;
            $this->rows[$key]['lease_until'] = $leaseUntil;

            return Reservation::acquired($token);
        }

        return Reservation::inProgress();
    }

    public function complete(string $key, string $token, array $result): void
    {
        $row = $this->rows[$key] ?? null;
        if ($row === null || $row['status'] !== 'in_progress' || !hash_equals($row['token'], $token)) {
            throw LeaseLost::for($key);
        }
        $this->rows[$key]['status'] = 'completed';
        $this->rows[$key]['result'] = $result;
    }

    public function release(string $key, string $token): void
    {
        $row = $this->rows[$key] ?? null;
        if ($row !== null && $row['status'] === 'in_progress' && hash_equals($row['token'], $token)) {
            unset($this->rows[$key]);
        }
    }

    private static function token(): string
    {
        return bin2hex(random_bytes(16));
    }
}
