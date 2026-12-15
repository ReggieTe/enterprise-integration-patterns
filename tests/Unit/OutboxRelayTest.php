<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Clock\FixedClock;
use Eip\Observability\InMemoryTelemetry;
use Eip\Outbox\InMemoryOutbox;
use Eip\Outbox\OutboxMessage;
use Eip\Outbox\OutboxRelay;
use Eip\Retry\PermanentFailure;
use Eip\Retry\RetryPolicy;
use Eip\Retry\TransientFailure;
use PHPUnit\Framework\TestCase;

final class OutboxRelayTest extends TestCase
{
    private FixedClock $clock;
    private InMemoryOutbox $outbox;
    /** @var list<string> "aggregate:type" in publish order */
    private array $published = [];
    /** @var array<string, \Throwable> type@aggregate => error to throw */
    private array $failures = [];
    private OutboxRelay $relay;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->outbox = new InMemoryOutbox();
        $publisher = function (OutboxMessage $m): void {
            $key = "{$m->type}@{$m->aggregateId}";
            if (isset($this->failures[$key])) {
                throw $this->failures[$key];
            }
            $this->published[] = "{$m->aggregateId}:{$m->type}";
        };
        $policy = new RetryPolicy(maxAttempts: 3, baseDelaySeconds: 30, maxDelaySeconds: 30, random: static fn (int $a, int $b): int => $b);
        $this->relay = new OutboxRelay($this->outbox, $publisher, $policy, $this->clock, new InMemoryTelemetry());
    }

    public function testPublishesInSequenceOrderOnce(): void
    {
        $this->outbox->append('A', 'order.placed', [], 'c');
        $this->outbox->append('B', 'order.placed', [], 'c');
        $this->outbox->append('A', 'order.shipped', [], 'c');

        self::assertSame(['published' => 3, 'deferred' => 0, 'parked' => 0, 'blocked' => 0], $this->relay->relay());
        self::assertSame(['A:order.placed', 'B:order.placed', 'A:order.shipped'], $this->published);
        self::assertSame(0, $this->relay->relay()['published'], 'nothing is published twice');
    }

    public function testAFailureHoldsBackLaterEventsForTheSameOrderOnly(): void
    {
        $this->outbox->append('A', 'order.placed', [], 'c');
        $this->outbox->append('B', 'order.placed', [], 'c');
        $this->outbox->append('A', 'order.canceled', [], 'c');
        $this->failures['order.placed@A'] = new TransientFailure('broker down');

        self::assertSame(['published' => 1, 'deferred' => 1, 'parked' => 0, 'blocked' => 1], $this->relay->relay());
        self::assertSame(['B:order.placed'], $this->published, 'A:order.canceled must not overtake A:order.placed');

        unset($this->failures['order.placed@A']);
        $this->relay->relay();
        self::assertSame(['B:order.placed'], $this->published, 'still inside the 30s backoff');

        $this->clock->advance(30);
        $this->relay->relay();
        self::assertSame(['B:order.placed', 'A:order.placed', 'A:order.canceled'], $this->published);
    }

    public function testParksAfterAPermanentFailureUntilAnOperatorUnparks(): void
    {
        $placed = $this->outbox->append('A', 'order.placed', [], 'c');
        $this->outbox->append('A', 'order.canceled', [], 'c');
        $this->failures['order.placed@A'] = new PermanentFailure('schema rejected');

        self::assertSame(1, $this->relay->relay()['parked']);
        $this->clock->advance(3600);
        $this->relay->relay();
        self::assertSame([], $this->published);
        self::assertSame(OutboxMessage::PARKED, $this->outbox->get($placed->id)?->status);
        self::assertSame('schema rejected', $this->outbox->get($placed->id)?->lastError);

        unset($this->failures['order.placed@A']);
        $this->relay->unpark($placed);
        $this->relay->relay();
        self::assertSame(['A:order.placed', 'A:order.canceled'], $this->published);
    }

    public function testParksAfterRetriesRunOut(): void
    {
        $m = $this->outbox->append('A', 'order.placed', [], 'c');
        $this->failures['order.placed@A'] = new TransientFailure('broker down');

        for ($i = 0; $i < 3; ++$i) {
            $this->relay->relay();
            $this->clock->advance(30);
        }

        self::assertSame(OutboxMessage::PARKED, $this->outbox->get($m->id)?->status);
        self::assertSame(3, $this->outbox->get($m->id)?->attempts);
    }
}
