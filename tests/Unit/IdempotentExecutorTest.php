<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Clock\FixedClock;
use Eip\Idempotency\IdempotencyConflict;
use Eip\Idempotency\IdempotentExecutor;
use Eip\Idempotency\InMemoryIdempotencyStore;
use Eip\Idempotency\LeaseLost;
use PHPUnit\Framework\TestCase;

final class IdempotentExecutorTest extends TestCase
{
    private FixedClock $clock;
    private InMemoryIdempotencyStore $store;
    private IdempotentExecutor $executor;
    private int $runs = 0;

    protected function setUp(): void
    {
        $this->clock = new FixedClock();
        $this->store = new InMemoryIdempotencyStore();
        $this->executor = new IdempotentExecutor($this->store, $this->clock, leaseSeconds: 60);
    }

    private function op(): callable
    {
        return function (): array {
            return ['run' => ++$this->runs];
        };
    }

    public function testRunsOnceAndReplaysTheStoredResult(): void
    {
        $first = $this->executor->execute('k', 'fp', $this->op());
        $second = $this->executor->execute('k', 'fp', $this->op());

        self::assertSame(['result' => ['run' => 1], 'replayed' => false], $first);
        self::assertSame(['result' => ['run' => 1], 'replayed' => true], $second);
        self::assertSame(1, $this->runs);
    }

    public function testRejectsTheSameKeyWithADifferentRequest(): void
    {
        $this->executor->execute('k', 'fp-a', $this->op());

        try {
            $this->executor->execute('k', 'fp-b', $this->op());
            self::fail('Expected a conflict.');
        } catch (IdempotencyConflict $e) {
            self::assertFalse($e->inProgress);
        }
        self::assertSame(1, $this->runs);
    }

    public function testRejectsADuplicateWhileTheFirstIsRunning(): void
    {
        $this->store->reserve('k', 'fp', $this->clock->now(), 60); // another worker holds it

        try {
            $this->executor->execute('k', 'fp', $this->op());
            self::fail('Expected a conflict.');
        } catch (IdempotencyConflict $e) {
            self::assertTrue($e->inProgress);
        }
        self::assertSame(0, $this->runs);
    }

    public function testTakesOverAKeyWhoseWorkerDied(): void
    {
        $this->store->reserve('k', 'fp', $this->clock->now(), 60);
        $this->clock->advance(61);

        self::assertSame(['run' => 1], $this->executor->execute('k', 'fp', $this->op())['result']);
    }

    public function testReleasesTheKeyWhenTheOperationFails(): void
    {
        try {
            $this->executor->execute('k', 'fp', static fn (): array => throw new \RuntimeException('ERP timeout'));
        } catch (\RuntimeException) {
        }

        self::assertSame(['run' => 1], $this->executor->execute('k', 'fp', $this->op())['result']);
    }

    /**
     * Worker A claims the key, stalls past its lease, worker B takes over and finishes. When A
     * finally finishes, its stale result must not overwrite B's.
     */
    public function testAStaleWorkerCannotCompleteAKeyItNoLongerOwns(): void
    {
        $workerB = new IdempotentExecutor($this->store, $this->clock, leaseSeconds: 60);
        $bResult = null;

        try {
            $this->executor->execute('k', 'fp', function () use ($workerB, &$bResult): array {
                $this->clock->advance(61);                       // A stalls past its lease
                $bResult = $workerB->execute('k', 'fp', static fn (): array => ['by' => 'B']);

                return ['by' => 'A'];                            // A finishes late
            });
            self::fail('A stale worker must not be able to complete.');
        } catch (LeaseLost) {
        }

        self::assertSame(['result' => ['by' => 'B'], 'replayed' => false], $bResult);
        self::assertSame(['by' => 'B'], $this->executor->execute('k', 'fp', $this->op())['result'], 'B\'s result is the stored one');
        self::assertSame(0, $this->runs);
    }

    public function testAStaleWorkerCannotReleaseTheNewOwnersClaim(): void
    {
        $a = $this->store->reserve('k', 'fp', $this->clock->now(), 60);
        $this->clock->advance(61);
        $b = $this->store->reserve('k', 'fp', $this->clock->now(), 60);
        self::assertNotSame($a->token, $b->token);

        $this->store->release('k', (string) $a->token);          // A gives up late

        try {
            $this->executor->execute('k', 'fp', $this->op());
            self::fail('B still holds the key.');
        } catch (IdempotencyConflict $e) {
            self::assertTrue($e->inProgress);
        }
        $this->store->complete('k', (string) $b->token, ['by' => 'B']);
        self::assertSame(['by' => 'B'], $this->executor->execute('k', 'fp', $this->op())['result']);
    }

    public function testFingerprintIgnoresObjectKeyOrderButNotListOrder(): void
    {
        self::assertSame(
            IdempotentExecutor::fingerprint(['a' => 1, 'b' => ['x' => 1, 'y' => 2]]),
            IdempotentExecutor::fingerprint(['b' => ['y' => 2, 'x' => 1], 'a' => 1]),
        );
        self::assertNotSame(IdempotentExecutor::fingerprint([1, 2]), IdempotentExecutor::fingerprint([2, 1]));
    }
}
