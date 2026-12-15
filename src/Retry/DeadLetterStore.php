<?php

declare(strict_types=1);

namespace Eip\Retry;

/** Where messages go when retrying stops. Nothing is dropped: an operator inspects, fixes and redrives. */
interface DeadLetterStore
{
    public function put(DeadLetter $letter): void;

    /** @return list<DeadLetter> */
    public function all(): array;

    /** Remove a letter so its message can be redriven (sent through processing again). */
    public function take(string $messageId): ?DeadLetter;
}
