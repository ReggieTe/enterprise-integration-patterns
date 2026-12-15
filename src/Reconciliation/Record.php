<?php

declare(strict_types=1);

namespace Eip\Reconciliation;

/** One order as one system sees it, normalised so the two sides can be compared field by field. */
final class Record
{
    public function __construct(
        public readonly string $reference,
        public readonly string $currency,
        public readonly int $totalMinor,
        public readonly string $status,
        public readonly ?\DateTimeImmutable $createdAt = null,
        public readonly ?string $documentId = null,
    ) {
    }

    /** @return array{currency: string, total_minor: int, status: string} */
    public function comparable(): array
    {
        return ['currency' => $this->currency, 'total_minor' => $this->totalMinor, 'status' => $this->status];
    }
}
