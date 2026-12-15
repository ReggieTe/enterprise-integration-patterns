<?php

declare(strict_types=1);

namespace Eip\Outbox;

/**
 * The transactional outbox: an event is written to the same database, in the same transaction,
 * as the state change it describes. Either both commit or neither does, so an order can't exist
 * without its `order.placed` event (or the reverse), and no dual write to a broker is needed.
 *
 *   BEGIN;
 *     INSERT INTO sales_order ...;
 *     INSERT INTO outbox (id, aggregate_id, type, payload, correlation_id) VALUES (...);
 *   COMMIT;
 *
 * A relay then publishes outbox rows, at least once and in order per aggregate.
 */
interface OutboxStore
{
    /** @param array<string, mixed> $payload */
    public function append(string $aggregateId, string $type, array $payload, string $correlationId): OutboxMessage;

    /** @return list<OutboxMessage> unpublished messages (pending or parked) in sequence order */
    public function unpublished(int $limit): array;

    public function save(OutboxMessage $message): void;
}
