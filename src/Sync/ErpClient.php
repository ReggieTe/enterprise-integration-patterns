<?php

declare(strict_types=1);

namespace Eip\Sync;

/**
 * The ERP side of the integration (SAP, Dynamics 365, NetSuite, Sage...). An adapter turns
 * HTTP or SOAP errors into ErpUnavailable (retry) or ErpRejected (dead-letter).
 */
interface ErpClient
{
    /**
     * Create a sales order. The idempotency key is sent with the request (header or external
     * reference field) so that a retried request can't create a second document.
     *
     * @param array<string, mixed> $salesOrder
     * @return string the ERP document number
     * @throws ErpUnavailable|ErpRejected
     */
    public function createSalesOrder(array $salesOrder, string $idempotencyKey): string;
}
