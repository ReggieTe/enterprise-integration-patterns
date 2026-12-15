<?php

declare(strict_types=1);

namespace Eip\Webhook;

use Eip\Clock\Clock;

/**
 * Verifies HMAC-SHA256 webhook signatures.
 *
 * Header format: `t=<unix seconds>,v1=<hex hmac>[,v1=<hex hmac>...]`.
 * The signed string is `<t>.<raw body>`: signing the timestamp with the body means an attacker
 * can't replay an old request with a fresh timestamp.
 *
 * - Several secrets can be active at once, so a secret can be rotated without downtime.
 * - Comparison uses hash_equals (constant time).
 * - Requests older or newer than the tolerance are rejected (replay window).
 * - The raw body is verified before it is parsed: never re-encode parsed JSON to verify.
 */
final class SignatureVerifier
{
    /** @param list<non-empty-string> $secrets */
    public function __construct(
        private readonly array $secrets,
        private readonly Clock $clock,
        private readonly int $toleranceSeconds = 300,
    ) {
        if ($secrets === []) {
            throw new \InvalidArgumentException('At least one signing secret is required.');
        }
    }

    public static function sign(string $secret, int $timestamp, string $body): string
    {
        return sprintf('t=%d,v1=%s', $timestamp, hash_hmac('sha256', $timestamp . '.' . $body, $secret));
    }

    /** @throws InvalidSignature */
    public function verify(string $header, string $body): void
    {
        [$timestamp, $signatures] = $this->parse($header);

        $age = $this->clock->now()->getTimestamp() - $timestamp;
        if (abs($age) > $this->toleranceSeconds) {
            throw InvalidSignature::outsideTolerance($age, $this->toleranceSeconds);
        }

        foreach ($this->secrets as $secret) {
            $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
            foreach ($signatures as $signature) {
                if (hash_equals($expected, $signature)) {
                    return;
                }
            }
        }

        throw InvalidSignature::mismatch();
    }

    /** @return array{int, list<string>} */
    private function parse(string $header): array
    {
        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't' && ctype_digit($value)) {
                $timestamp = (int) $value;
            } elseif ($key === 'v1' && preg_match('/^[0-9a-f]{64}$/', $value) === 1) {
                $signatures[] = $value;
            }
        }
        if ($timestamp === null || $signatures === []) {
            throw InvalidSignature::malformed();
        }

        return [$timestamp, $signatures];
    }
}
