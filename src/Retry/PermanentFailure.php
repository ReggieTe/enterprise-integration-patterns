<?php

declare(strict_types=1);

namespace Eip\Retry;

/** Retrying will not help: validation errors, 4xx other than 408/429, unknown SKU. Goes straight to dead-letter. */
class PermanentFailure extends \RuntimeException
{
}
