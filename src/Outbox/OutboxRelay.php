<?php

declare(strict_types=1);

namespace Eip\Outbox;

use Eip\Clock\Clock;
use Eip\Observability\Telemetry;
use Eip\Retry\PermanentFailure;
use Eip\Retry\RetryPolicy;

/**
 * Publishes outbox messages to a broker or downstream consumer.
 *
 * Guarantees:
 * - At least once: a message is marked published only after the publisher returns. A crash in
 *   between means it is sent again, so consumers must be idempotent (see OrderSyncHandler).
 * - In order per aggregate: while an earlier message for the same order is unpublished (waiting
 *   for a retry, or parked after failing for good), later ones for that order wait too. Other
 *   orders keep flowing. Without this, `order.cancelled` could reach the ERP before `order.placed`.
 *
 * Run several relays safely by claiming rows with `SELECT ... FOR UPDATE SKIP LOCKED`.
 */
final class OutboxRelay
{
    /** @param callable(OutboxMessage): void $publisher */
    public function __construct(
        private readonly OutboxStore $store,
        private $publisher,
        private readonly RetryPolicy $policy,
        private readonly Clock $clock,
        private readonly Telemetry $telemetry,
    ) {
    }

    /** @return array{published: int, deferred: int, parked: int, blocked: int} */
    public function relay(int $batchSize = 100): array
    {
        $now = $this->clock->now();
        $stats = ['published' => 0, 'deferred' => 0, 'parked' => 0, 'blocked' => 0];
        $blocked = [];

        foreach ($this->store->unpublished($batchSize) as $message) {
            if (isset($blocked[$message->aggregateId])) {
                ++$stats['blocked'];
                continue;
            }
            if ($message->status === OutboxMessage::PARKED
                || ($message->nextAttemptAt !== null && $message->nextAttemptAt > $now)) {
                $blocked[$message->aggregateId] = true;
                continue;
            }

            ++$message->attempts;
            $context = ['message_id' => $message->id, 'aggregate_id' => $message->aggregateId, 'type' => $message->type, 'correlation_id' => $message->correlationId, 'attempt' => $message->attempts];
            try {
                ($this->publisher)($message);
            } catch (\Throwable $e) {
                $message->lastError = $e->getMessage();
                $blocked[$message->aggregateId] = true;
                if ($e instanceof PermanentFailure || !$this->policy->shouldRetry($message->attempts)) {
                    $message->status = OutboxMessage::PARKED;
                    ++$stats['parked'];
                    $this->telemetry->event('error', 'outbox.parked', $context + ['error' => $e->getMessage()]);
                    $this->telemetry->increment('outbox_parked_total', ['type' => $message->type]);
                } else {
                    $message->nextAttemptAt = $now->modify('+' . $this->policy->delayFor($message->attempts) . ' seconds');
                    ++$stats['deferred'];
                    $this->telemetry->event('warning', 'outbox.deferred', $context + ['error' => $e->getMessage()]);
                }
                $this->store->save($message);
                continue;
            }

            $message->status = OutboxMessage::PUBLISHED;
            $message->lastError = null;
            $this->store->save($message);
            ++$stats['published'];
            $this->telemetry->increment('outbox_published_total', ['type' => $message->type]);
        }

        return $stats;
    }

    /** After an operator fixes the cause, put a parked message back in line. */
    public function unpark(OutboxMessage $message): void
    {
        if ($message->status !== OutboxMessage::PARKED) {
            throw new \LogicException("Message {$message->id} is not parked.");
        }
        $message->status = OutboxMessage::PENDING;
        $message->attempts = 0;
        $message->nextAttemptAt = null;
        $this->store->save($message);
    }
}
