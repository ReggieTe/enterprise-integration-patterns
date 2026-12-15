<?php

declare(strict_types=1);

namespace Eip\Observability;

use Eip\Clock\Clock;

/** Writes one JSON object per line (stderr by default), ready for any log shipper. */
final class JsonLinesTelemetry implements Telemetry
{
    /** @param resource|null $stream */
    public function __construct(private readonly Clock $clock, private $stream = null)
    {
        $this->stream ??= STDERR;
    }

    public function event(string $level, string $name, array $context = []): void
    {
        $this->write(['ts' => $this->clock->now()->format(DATE_RFC3339_EXTENDED), 'level' => $level, 'event' => $name] + $context);
    }

    public function increment(string $metric, array $tags = []): void
    {
        $this->write(['ts' => $this->clock->now()->format(DATE_RFC3339_EXTENDED), 'metric' => $metric, 'inc' => 1] + $tags);
    }

    /** @param array<string, mixed> $record */
    private function write(array $record): void
    {
        fwrite($this->stream, json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
    }
}
