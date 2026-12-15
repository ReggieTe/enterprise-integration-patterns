<?php

declare(strict_types=1);

namespace Eip\Sync;

use Eip\Retry\PermanentFailure;

/** The ERP refused the document (unknown item code, closed period, credit block). Needs a person. */
final class ErpRejected extends PermanentFailure
{
}
