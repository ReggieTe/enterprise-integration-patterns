<?php

declare(strict_types=1);

namespace Eip\Retry;

/** Worth retrying: timeouts, 5xx, 429, lock contention, the other side being down. */
class TransientFailure extends \RuntimeException
{
}
