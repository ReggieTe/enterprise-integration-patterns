<?php

declare(strict_types=1);

namespace Eip\Observability;

final class InMemoryTelemetry implements Telemetry
{
    /** @var list<array{level: string, name: string, context: array<string, scalar|null>}> */
    public array $events = [];
    /** @var array<string, int> metric{tag=value,...} => count */
    public array $counters = [];

    public function event(string $level, string $name, array $context = []): void
    {
        $this->events[] = ['level' => $level, 'name' => $name, 'context' => $context];
    }

    public function increment(string $metric, array $tags = []): void
    {
        ksort($tags);
        $key = $metric . ($tags === [] ? '' : '{' . http_build_query($tags, '', ',') . '}');
        $this->counters[$key] = ($this->counters[$key] ?? 0) + 1;
    }

    /** @return list<string> */
    public function names(): array
    {
        return array_map(static fn (array $e): string => $e['name'], $this->events);
    }
}
