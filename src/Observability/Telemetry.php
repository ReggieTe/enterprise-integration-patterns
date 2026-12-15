<?php

declare(strict_types=1);

namespace Eip\Observability;

/**
 * Structured logs and counters. Every record carries a correlation id, so one order can be
 * followed from webhook to ERP and back. Adapt to Monolog / OpenTelemetry in a real app.
 */
interface Telemetry
{
    /** @param array<string, scalar|null> $context */
    public function event(string $level, string $name, array $context = []): void;

    /** @param array<string, string> $tags */
    public function increment(string $metric, array $tags = []): void;
}
