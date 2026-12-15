<?php

declare(strict_types=1);

namespace Eip\Reconciliation;

use Eip\Clock\Clock;

/**
 * Compares the orders commerce knows about with the sales orders the ERP holds, for a period.
 *
 * Integrations drift even when every message is handled correctly: someone edits an order in
 * the ERP, a message is parked, a manual import runs twice. Reconciliation is the safety net that
 * finds the drift, rather than waiting for finance to find it at month end.
 */
final class Reconciler
{
    /** @param array<string, string> $statusMap commerce status => the ERP status it should correspond to */
    public function __construct(
        private readonly Clock $clock,
        private readonly array $statusMap = [],
        private readonly int $graceSeconds = 900,
    ) {
    }

    /**
     * @param iterable<Record> $commerce
     * @param iterable<Record> $erp
     */
    public function reconcile(iterable $commerce, iterable $erp): Report
    {
        $erpByRef = [];
        foreach ($erp as $record) {
            $erpByRef[$record->reference][] = $record;
        }

        $matched = $missing = $inFlight = $mismatches = $duplicates = [];
        $cutoff = $this->clock->now()->getTimestamp() - $this->graceSeconds;
        $seen = [];

        foreach ($commerce as $c) {
            $seen[$c->reference] = true;
            $candidates = $erpByRef[$c->reference] ?? [];
            if ($candidates === []) {
                if ($c->createdAt !== null && $c->createdAt->getTimestamp() > $cutoff) {
                    $inFlight[] = $c;
                } else {
                    $missing[] = $c;
                }
                continue;
            }
            if (count($candidates) > 1) {
                $duplicates[$c->reference] = $candidates;
            }

            $expected = $c->comparable();
            $expected['status'] = $this->statusMap[$c->status] ?? $c->status;
            $diff = [];
            foreach ($candidates[0]->comparable() as $field => $value) {
                if ($expected[$field] !== $value) {
                    $diff[$field] = ['commerce' => $expected[$field], 'erp' => $value];
                }
            }
            if ($diff !== []) {
                $mismatches[$c->reference] = $diff;
            } elseif (count($candidates) === 1) {
                $matched[] = $c->reference;
            }
        }

        $orphans = [];
        foreach ($erpByRef as $ref => $records) {
            if (!isset($seen[$ref])) {
                array_push($orphans, ...$records);
            }
        }

        return new Report($matched, $missing, $inFlight, $orphans, $duplicates, $mismatches);
    }
}
