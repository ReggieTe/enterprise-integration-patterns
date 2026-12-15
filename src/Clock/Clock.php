<?php

declare(strict_types=1);

namespace Eip\Clock;

/** Time is injected everywhere, so tests and replays are deterministic. */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
