<?php

declare(strict_types=1);

namespace Eip\Outbox;

final class InMemoryOutbox implements OutboxStore
{
    /** @var array<string, OutboxMessage> */
    private array $messages = [];
    private int $sequence = 0;

    public function append(string $aggregateId, string $type, array $payload, string $correlationId): OutboxMessage
    {
        $seq = ++$this->sequence;
        $message = new OutboxMessage(sprintf('evt_%08d', $seq), $seq, $aggregateId, $type, $payload, $correlationId);

        return $this->messages[$message->id] = $message;
    }

    public function unpublished(int $limit): array
    {
        $rows = array_filter($this->messages, static fn (OutboxMessage $m): bool => $m->status !== OutboxMessage::PUBLISHED);
        usort($rows, static fn (OutboxMessage $a, OutboxMessage $b): int => $a->sequence <=> $b->sequence);

        return array_slice($rows, 0, $limit);
    }

    public function save(OutboxMessage $message): void
    {
        $this->messages[$message->id] = $message;
    }

    public function get(string $id): ?OutboxMessage
    {
        return $this->messages[$id] ?? null;
    }
}
