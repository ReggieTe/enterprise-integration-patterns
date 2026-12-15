<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Clock\FixedClock;
use Eip\Webhook\InvalidSignature;
use Eip\Webhook\SignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SignatureVerifierTest extends TestCase
{
    private const BODY = '{"id":"evt_1","type":"order.placed"}';

    private FixedClock $clock;

    protected function setUp(): void
    {
        $this->clock = new FixedClock('2026-03-02T09:15:00Z');
    }

    private function now(): int
    {
        return $this->clock->now()->getTimestamp();
    }

    public function testAcceptsAValidSignature(): void
    {
        $this->expectNotToPerformAssertions();
        (new SignatureVerifier(['s3cret'], $this->clock))->verify(SignatureVerifier::sign('s3cret', $this->now(), self::BODY), self::BODY);
    }

    public function testAcceptsTheOldSecretDuringRotation(): void
    {
        $this->expectNotToPerformAssertions();
        $verifier = new SignatureVerifier(['new-secret', 'old-secret'], $this->clock);
        $verifier->verify(SignatureVerifier::sign('old-secret', $this->now(), self::BODY), self::BODY);
    }

    public function testAcceptsWhenAnyOfSeveralSignaturesMatches(): void
    {
        $this->expectNotToPerformAssertions();
        $good = SignatureVerifier::sign('s3cret', $this->now(), self::BODY);
        $header = $good . ',v1=' . str_repeat('0', 64);
        (new SignatureVerifier(['s3cret'], $this->clock))->verify($header, self::BODY);
    }

    /** @return iterable<string, array{string, string}> */
    public static function rejected(): iterable
    {
        $t = (new FixedClock('2026-03-02T09:15:00Z'))->now()->getTimestamp();
        yield 'tampered body' => [SignatureVerifier::sign('s3cret', $t, self::BODY), self::BODY . ' '];
        yield 'wrong secret' => [SignatureVerifier::sign('other', $t, self::BODY), self::BODY];
        yield 'replayed: too old' => [SignatureVerifier::sign('s3cret', $t - 301, self::BODY), self::BODY];
        yield 'clock skew: too far ahead' => [SignatureVerifier::sign('s3cret', $t + 301, self::BODY), self::BODY];
        yield 'timestamp swapped after signing' => [str_replace("t={$t}", 't=' . ($t + 10), SignatureVerifier::sign('s3cret', $t, self::BODY)), self::BODY];
        yield 'empty header' => ['', self::BODY];
        yield 'no signature' => ["t={$t}", self::BODY];
        yield 'not hex' => ["t={$t},v1=" . str_repeat('z', 64), self::BODY];
    }

    #[DataProvider('rejected')]
    public function testRejects(string $header, string $body): void
    {
        $this->expectException(InvalidSignature::class);
        (new SignatureVerifier(['s3cret'], $this->clock))->verify($header, $body);
    }

    public function testRequiresASecret(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SignatureVerifier([], $this->clock);
    }
}
