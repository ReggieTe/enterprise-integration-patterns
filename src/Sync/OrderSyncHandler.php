<?php

declare(strict_types=1);

namespace Eip\Sync;

use Eip\Idempotency\IdempotentExecutor;
use Eip\Retry\Message;

/**
 * Handles `order.placed`: map the order, then create the ERP sales order exactly once.
 *
 * Two layers stop duplicates. Our idempotency store skips orders already synced (cheap, local),
 * and the ERP receives the same idempotency key, which covers the gap where the ERP succeeded
 * but our process died before recording it.
 */
final class OrderSyncHandler
{
    public function __construct(
        private readonly OrderMapper $mapper,
        private readonly ErpClient $erp,
        private readonly IdempotentExecutor $idempotency,
    ) {
    }

    /** @return array{erp_document: string, external_reference: string, replayed: bool} */
    public function __invoke(Message $message): array
    {
        $order = $message->payload['order'] ?? null;
        if (!is_array($order) || !isset($order['increment_id'], $order['created_at'])) {
            throw new InvalidOrder('Message has no order with increment_id and created_at.');
        }
        $salesOrder = $this->mapper->toErpSalesOrder($order);
        $key = 'erp-sales-order:' . $salesOrder['external_reference'];

        $run = $this->idempotency->execute(
            $key,
            IdempotentExecutor::fingerprint($salesOrder),
            fn (): array => ['erp_document' => $this->erp->createSalesOrder($salesOrder, $key)],
        );

        return [
            'erp_document' => (string) $run['result']['erp_document'],
            'external_reference' => $salesOrder['external_reference'],
            'replayed' => $run['replayed'],
        ];
    }
}
