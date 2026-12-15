<?php

declare(strict_types=1);

namespace Eip\Reconciliation;

final class Report
{
    /**
     * @param list<string> $matched
     * @param list<Record> $missingInErp     in commerce, not in the ERP, older than the grace period: resync
     * @param list<Record> $inFlight         in commerce, not yet in the ERP, still inside the grace period
     * @param list<Record> $missingInCommerce in the ERP with no commerce order: investigate (manual entry? test data?)
     * @param array<array-key, list<Record>> $duplicatesInErp more than one ERP document for one order: void the extras
     * @param array<array-key, array<string, array{commerce: string|int, erp: string|int}>> $mismatches reference => field => values
     *
     * Keyed by order reference. PHP turns numeric-string keys ("100004211") into ints, so cast keys
     * with (string) when reading them; actions() already does.
     */
    public function __construct(
        public readonly array $matched,
        public readonly array $missingInErp,
        public readonly array $inFlight,
        public readonly array $missingInCommerce,
        public readonly array $duplicatesInErp,
        public readonly array $mismatches,
    ) {
    }

    public function isClean(): bool
    {
        return $this->missingInErp === [] && $this->missingInCommerce === []
            && $this->duplicatesInErp === [] && $this->mismatches === [];
    }

    /** @return array<string, int> */
    public function summary(): array
    {
        return [
            'matched' => count($this->matched),
            'missing_in_erp' => count($this->missingInErp),
            'in_flight' => count($this->inFlight),
            'missing_in_commerce' => count($this->missingInCommerce),
            'duplicates_in_erp' => count($this->duplicatesInErp),
            'mismatches' => count($this->mismatches),
        ];
    }

    /**
     * What to do about each finding. Only resyncs are safe to automate; everything that would change
     * or remove a financial document goes to a person.
     *
     * @return list<array{action: string, reference: string, detail: string}>
     */
    public function actions(): array
    {
        $actions = [];
        foreach ($this->missingInErp as $r) {
            $actions[] = ['action' => 'resync', 'reference' => $r->reference, 'detail' => 'Re-publish order.placed; the ERP idempotency key prevents a duplicate.'];
        }
        foreach ($this->duplicatesInErp as $ref => $records) {
            $docs = implode(', ', array_map(static fn (Record $r): string => (string) $r->documentId, $records));
            $actions[] = ['action' => 'manual_review', 'reference' => (string) $ref, 'detail' => "Duplicate ERP documents: {$docs}. Keep one, void the rest."];
        }
        foreach ($this->mismatches as $ref => $fields) {
            $actions[] = ['action' => 'manual_review', 'reference' => (string) $ref, 'detail' => 'Fields differ: ' . implode(', ', array_keys($fields)) . '.'];
        }
        foreach ($this->missingInCommerce as $r) {
            $actions[] = ['action' => 'manual_review', 'reference' => $r->reference, 'detail' => 'ERP document ' . ($r->documentId ?? '?') . ' has no commerce order.'];
        }

        return $actions;
    }
}
