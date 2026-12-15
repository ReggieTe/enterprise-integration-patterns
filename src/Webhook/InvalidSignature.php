<?php

declare(strict_types=1);

namespace Eip\Webhook;

final class InvalidSignature extends \RuntimeException
{
    public static function malformed(): self
    {
        return new self('Signature header is missing or malformed.');
    }

    public static function outsideTolerance(int $age, int $tolerance): self
    {
        return new self(sprintf('Signature timestamp is %ds away from now; the limit is %ds.', $age, $tolerance));
    }

    public static function mismatch(): self
    {
        return new self('Signature does not match any active secret.');
    }
}
