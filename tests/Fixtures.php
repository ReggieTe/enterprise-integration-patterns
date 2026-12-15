<?php

declare(strict_types=1);

namespace Eip\Tests;

final class Fixtures
{
    /** @return array<string, mixed> */
    public static function json(string $file): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__) . '/' . $file), true, 512, JSON_THROW_ON_ERROR);
    }

    public static function raw(string $file): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/' . $file);
    }

    /** @return array<string, mixed> the order from examples/order-placed.json, optionally changed */
    public static function order(array $changes = []): array
    {
        return array_replace_recursive(self::json('examples/order-placed.json')['data']['order'], $changes);
    }
}
