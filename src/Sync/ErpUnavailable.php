<?php

declare(strict_types=1);

namespace Eip\Sync;

use Eip\Retry\TransientFailure;

/** Timeout, connection error, 5xx, 408 or 429 from the ERP. */
final class ErpUnavailable extends TransientFailure
{
}
