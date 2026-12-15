<?php

declare(strict_types=1);

namespace Eip\Idempotency;

/**
 * A worker tried to complete or release a key it no longer owns: its lease expired and another
 * worker took the key over. Its result is not recorded; the current owner's result wins.
 *
 * The operation itself may already have had an effect (for example an ERP call). That is why the
 * remote side must also receive the idempotency key: local fencing stops a stale worker from
 * overwriting the record, and the remote key stops it from creating a second document.
 */
final class LeaseLost extends \RuntimeException
{
    public static function for(string $key): self
    {
        return new self("Lease on idempotency key {$key} was lost to another worker; result not recorded.");
    }
}
