<?php

declare(strict_types=1);

namespace Eip\Tests\Scenario;

use Eip\Outbox\InMemoryOutbox;
use Eip\Outbox\OutboxMessage;
use Eip\Outbox\OutboxRelay;
use Eip\Reconciliation\Reconciler;
use Eip\Reconciliation\Record;
use Eip\Retry\Message;
use Eip\Retry\Outcome;
use Eip\Retry\RetryPolicy;
use Eip\Sync\ErpUnavailable;
use Eip\Sync\MinorUnits;
use Eip\Tests\Fixtures;
use Eip\Tests\Harness;
use PHPUnit\Framework\TestCase;

/**
 * End-to-end failure scenarios from docs/failure-scenarios.md. Each one asserts the property
 * that matters to the business: one ERP document per order, nothing lost, drift detected.
 */
final class FailureScenariosTest extends TestCase
{
    private Harness $h;

    protected function setUp(): void
    {
        $this->h = new Harness();
    }

    private function message(array $order): Message
    {
        return new Message('evt_' . $order['increment_id'], 'order.placed', ['order' => $order], 'corr-' . $order['increment_id']);
    }

    /** @return list<Record> */
    private function erpRecords(): array
    {
        return array_map(
            static fn (array $d): Record => new Record($d['external_reference'], $d['currency'], MinorUnits::fromDecimal($d['total_amount'], $d['currency']), 'OPEN', null, $d['document']),
            $this->h->erp->export(),
        );
    }

    private function commerceRecord(array $order): Record
    {
        return new Record($order['increment_id'], $order['currency'], $order['totals']['grand_total_minor'], 'processing', new \DateTimeImmutable($order['created_at']));
    }

    /** Scenario 1: the ERP creates the order, but the response is lost (timeout on the way back). */
    public function testLostResponseDoesNotCreateASecondErpDocument(): void
    {
        $this->h->erp->failNext(new ErpUnavailable('read timeout after 30s'), afterCreating: true);
        $order = Fixtures::order();

        $first = $this->h->processor->process($this->message($order), $this->h->sync);
        self::assertSame(Outcome::RETRY_SCHEDULED, $first->status);
        self::assertCount(1, $this->h->erp->documents, 'the ERP did create it');

        $second = $this->h->processor->process($first->message, $this->h->sync);
        self::assertSame(Outcome::DELIVERED, $second->status);
        self::assertSame('SO000001', $second->result['erp_document']);
        self::assertCount(1, $this->h->erp->documents, 'the retry reused the same idempotency key');
        self::assertSame(2, $this->h->erp->calls);
    }

    /** Scenario 2: a long ERP outage exhausts the retries; reconciliation finds the gap; a redrive closes it. */
    public function testAnOutageIsCaughtByReconciliationAndRepairedByRedrive(): void
    {
        $ok = Fixtures::order(['increment_id' => '100004210']);
        $lost = Fixtures::order();
        $this->h->processor->process($this->message($ok), $this->h->sync);

        $message = $this->message($lost);
        for ($i = 0; $i < 5; ++$i) {
            $this->h->erp->failNext(new ErpUnavailable('503 Service Unavailable'));
            $outcome = $this->h->processor->process($message, $this->h->sync);
            $message = $outcome->message;
        }
        self::assertSame(Outcome::DEAD_LETTERED, $outcome->status);

        $this->h->clock->advance(3600);
        $reconciler = new Reconciler($this->h->clock, ['processing' => 'OPEN']);
        $report = $reconciler->reconcile([$this->commerceRecord($ok), $this->commerceRecord($lost)], $this->erpRecords());
        self::assertSame([['action' => 'resync', 'reference' => '100004211', 'detail' => 'Re-publish order.placed; the ERP idempotency key prevents a duplicate.']], $report->actions());

        $letter = $this->h->deadLetters->take('evt_100004211');
        self::assertNotNull($letter);
        self::assertSame(Outcome::DELIVERED, $this->h->processor->process($letter->message, $this->h->sync)->status);

        $after = $reconciler->reconcile([$this->commerceRecord($ok), $this->commerceRecord($lost)], $this->erpRecords());
        self::assertTrue($after->isClean());
        self::assertSame(2, $after->summary()['matched']);
    }

    /** Scenario 3: an order edited by hand in the ERP is reported, not silently overwritten. */
    public function testAManualErpEditShowsUpAsAMismatch(): void
    {
        $order = Fixtures::order();
        $this->h->processor->process($this->message($order), $this->h->sync);
        $key = array_key_first($this->h->erp->documents);
        $this->h->erp->documents[$key]['order']['total_amount'] = '735.55';

        $report = (new Reconciler($this->h->clock, ['processing' => 'OPEN']))->reconcile([$this->commerceRecord($order)], $this->erpRecords());

        self::assertSame(['100004211' => ['total_minor' => ['commerce' => 78555, 'erp' => 73555]]], $report->mismatches);
        self::assertSame('manual_review', $report->actions()[0]['action']);
    }

    /** Scenario 4: the outbox relay crashes after publishing but before marking; the consumer absorbs the redelivery. */
    public function testOutboxRedeliveryIsAbsorbedByTheIdempotentConsumer(): void
    {
        $outbox = new InMemoryOutbox();
        $order = Fixtures::order();
        $outbox->append($order['increment_id'], 'order.placed', ['order' => $order], 'corr-1');

        $deliveries = 0;
        $crashOnce = true;
        $publisher = function (OutboxMessage $m) use (&$deliveries, &$crashOnce): void {
            ++$deliveries;
            ($this->h->sync)(new Message($m->id, $m->type, $m->payload, $m->correlationId));
            if ($crashOnce) {
                $crashOnce = false;
                throw new \RuntimeException('relay killed before it could mark the row published');
            }
        };
        $relay = new OutboxRelay($outbox, $publisher, new RetryPolicy(3, 1, 1, static fn (int $a, int $b): int => $b), $this->h->clock, $this->h->telemetry);

        $relay->relay();
        $this->h->clock->advance(1);
        $relay->relay();

        self::assertSame(2, $deliveries, 'at-least-once: delivered twice');
        self::assertCount(1, $this->h->erp->documents, 'effectively once: one ERP document');
        self::assertSame(1, $this->h->erp->calls, 'the second delivery was answered from the idempotency store');
        self::assertSame([], $outbox->unpublished(10));
    }
}
