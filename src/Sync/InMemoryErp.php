<?php

declare(strict_types=1);

namespace Eip\Sync;

/**
 * A stand-in ERP for tests and demos. Like a well-behaved ERP, it honours idempotency keys.
 * Failures can be scripted: `failNext(new ErpUnavailable('timeout'))`. A failure can also be
 * scripted *after* the document is created, to simulate a lost response.
 */
final class InMemoryErp implements ErpClient
{
    /** @var array<string, array{document: string, order: array<string, mixed>}> keyed by idempotency key */
    public array $documents = [];
    public int $calls = 0;
    /** @var list<array{\Throwable, bool}> */
    private array $script = [];

    public function failNext(\Throwable $error, bool $afterCreating = false): void
    {
        $this->script[] = [$error, $afterCreating];
    }

    public function createSalesOrder(array $salesOrder, string $idempotencyKey): string
    {
        ++$this->calls;
        [$error, $afterCreating] = array_shift($this->script) ?? [null, false];
        if ($error !== null && !$afterCreating) {
            throw $error;
        }
        $this->documents[$idempotencyKey] ??= [
            'document' => sprintf('SO%06d', count($this->documents) + 1),
            'order' => $salesOrder,
        ];
        if ($error !== null) {
            throw $error;
        }

        return $this->documents[$idempotencyKey]['document'];
    }

    /** @return list<array<string, mixed>> the ERP's view, for reconciliation */
    public function export(): array
    {
        return array_values(array_map(
            static fn (array $d): array => ['document' => $d['document']] + $d['order'],
            $this->documents,
        ));
    }
}
