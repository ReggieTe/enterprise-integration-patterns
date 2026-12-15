<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Clock\FixedClock;
use Eip\Observability\InMemoryTelemetry;
use Eip\Retry\InMemoryDeadLetterStore;
use Eip\Retry\Message;
use Eip\Retry\Outcome;
use Eip\Retry\PermanentFailure;
use Eip\Retry\RetryingProcessor;
use Eip\Retry\RetryPolicy;
use Eip\Retry\TransientFailure;
use PHPUnit\Framework\TestCase;

final class RetryingProcessorTest extends TestCase
{
    private FixedClock $clock;
    private InMemoryDeadLetterStore $dlq;
    private InMemoryTelemetry $telemetry;
    private RetryingProcessor $processor;

    protected function setUp(): void
    {
        $this->clock = new FixedClock('2026-01-01T00:00:00Z');
        $this->dlq = new InMemoryDeadLetterStore();
        $this->telemetry = new InMemoryTelemetry();
        // Deterministic "jitter": always the ceiling.
        $policy = new RetryPolicy(maxAttempts: 3, baseDelaySeconds: 10, maxDelaySeconds: 15, random: static fn (int $min, int $max): int => $max);
        $this->processor = new RetryingProcessor($policy, $this->dlq, $this->clock, $this->telemetry);
    }

    private function message(): Message
    {
        return new Message('msg-1', 'order.placed', ['n' => 1], 'corr-1');
    }

    public function testDelivers(): void
    {
        $outcome = $this->processor->process($this->message(), static fn (Message $m): array => ['ok' => $m->attempts]);

        self::assertSame(Outcome::DELIVERED, $outcome->status);
        self::assertSame(['ok' => 1], $outcome->result);
        self::assertSame(1, $this->telemetry->counters['messages_delivered_total{type=order.placed}']);
    }

    public function testBacksOffExponentiallyUpToTheCapThenDeadLetters(): void
    {
        $fail = static fn (): array => throw new TransientFailure('ERP timeout');

        $first = $this->processor->process($this->message(), $fail);
        self::assertSame(Outcome::RETRY_SCHEDULED, $first->status);
        self::assertSame('2026-01-01T00:00:10+00:00', $first->retryAt?->format(DATE_ATOM));

        $second = $this->processor->process($first->message, $fail);
        self::assertSame('2026-01-01T00:00:15+00:00', $second->retryAt?->format(DATE_ATOM), 'capped at 15s, not 20s');

        $third = $this->processor->process($second->message, $fail);
        self::assertSame(Outcome::DEAD_LETTERED, $third->status);
        self::assertSame('retries_exhausted', $this->dlq->all()[0]->reason);
        self::assertSame(3, $this->dlq->all()[0]->message->attempts);
    }

    public function testPermanentFailuresSkipRetries(): void
    {
        $outcome = $this->processor->process($this->message(), static fn (): array => throw new PermanentFailure('Unknown SKU'));

        self::assertSame(Outcome::DEAD_LETTERED, $outcome->status);
        self::assertSame('permanent_failure', $this->dlq->all()[0]->reason);
        self::assertSame('Unknown SKU', $this->dlq->all()[0]->lastError);
        self::assertContains('message.dead_lettered', $this->telemetry->names());
    }

    public function testADeadLetterCanBeRedrivenAfterTheFix(): void
    {
        $this->processor->process($this->message(), static fn (): array => throw new PermanentFailure('Unknown SKU'));

        $letter = $this->dlq->take('msg-1');
        self::assertNotNull($letter);
        $outcome = $this->processor->process($letter->message, static fn (): array => ['ok' => true]);

        self::assertSame(Outcome::DELIVERED, $outcome->status);
        self::assertSame([], $this->dlq->all());
    }

    public function testJitterStaysWithinTheCeiling(): void
    {
        $policy = new RetryPolicy(maxAttempts: 10, baseDelaySeconds: 2, maxDelaySeconds: 60);
        for ($attempt = 1; $attempt <= 10; ++$attempt) {
            $delay = $policy->delayFor($attempt);
            self::assertGreaterThanOrEqual(0, $delay);
            self::assertLessThanOrEqual(min(60, 2 * 2 ** ($attempt - 1)), $delay);
        }
    }
}
