<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Clock\FixedClock;
use Eip\Reconciliation\Reconciler;
use Eip\Reconciliation\Record;
use PHPUnit\Framework\TestCase;

final class ReconcilerTest extends TestCase
{
    private function c(string $ref, int $total = 1000, string $status = 'processing', string $created = '2026-03-02T08:00:00Z'): Record
    {
        return new Record($ref, 'ZAR', $total, $status, new \DateTimeImmutable($created));
    }

    private function e(string $ref, int $total = 1000, string $status = 'OPEN', string $doc = 'SO1'): Record
    {
        return new Record($ref, 'ZAR', $total, $status, null, $doc);
    }

    public function testFindsEveryKindOfDrift(): void
    {
        $reconciler = new Reconciler(new FixedClock('2026-03-02T10:00:00Z'), ['processing' => 'OPEN', 'canceled' => 'CANCELLED'], graceSeconds: 900);

        $report = $reconciler->reconcile(
            [
                $this->c('100'),                                             // matched
                $this->c('101'),                                             // missing in ERP
                $this->c('102', created: '2026-03-02T09:55:00Z'),            // in flight
                $this->c('103', total: 1000),                                // amount differs
                $this->c('104', status: 'canceled'),                         // ERP still open
                $this->c('105'),                                             // duplicated in ERP
            ],
            [
                $this->e('100'),
                $this->e('103', total: 990, doc: 'SO3'),
                $this->e('104', doc: 'SO4'),
                $this->e('105', doc: 'SO5'),
                $this->e('105', doc: 'SO6'),
                $this->e('999', doc: 'SO9'),                                 // no commerce order
            ],
        );

        self::assertSame(['100'], $report->matched);
        self::assertSame(['101'], array_map(static fn (Record $r): string => $r->reference, $report->missingInErp));
        self::assertSame(['102'], array_map(static fn (Record $r): string => $r->reference, $report->inFlight));
        self::assertSame(['999'], array_map(static fn (Record $r): string => $r->reference, $report->missingInCommerce));
        self::assertSame(['105'], array_map('strval', array_keys($report->duplicatesInErp)));
        self::assertSame([
            '103' => ['total_minor' => ['commerce' => 1000, 'erp' => 990]],
            '104' => ['status' => ['commerce' => 'CANCELLED', 'erp' => 'OPEN']],
        ], $report->mismatches);
        self::assertFalse($report->isClean());
        self::assertSame(
            [['resync', '101'], ['manual_review', '105'], ['manual_review', '103'], ['manual_review', '104'], ['manual_review', '999']],
            array_map(static fn (array $a): array => [$a['action'], $a['reference']], $report->actions()),
        );
        foreach ($report->actions() as $action) {
            self::assertIsString($action['reference'], 'numeric order numbers must stay strings');
        }
    }

    public function testInFlightOrdersAloneAreClean(): void
    {
        $report = (new Reconciler(new FixedClock('2026-03-02T08:05:00Z')))->reconcile([$this->c('1')], []);

        self::assertTrue($report->isClean());
        self::assertSame(1, $report->summary()['in_flight']);
    }
}
