<?php

declare(strict_types=1);

namespace Eip\Sync;

use Eip\Retry\PermanentFailure;

/** The order can't be mapped. Retrying the same data gives the same answer. */
final class InvalidOrder extends PermanentFailure
{
}
