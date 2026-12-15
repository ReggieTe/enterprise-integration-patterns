<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Sync\InvalidOrder;
use Eip\Sync\MinorUnits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MinorUnitsTest extends TestCase
{
    /** @return iterable<array{int, string, string}> */
    public static function amounts(): iterable
    {
        yield [123456, 'ZAR', '1234.56'];
        yield [5, 'ZAR', '0.05'];
        yield [-5, 'USD', '-0.05'];
        yield [0, 'EUR', '0.00'];
        yield [1500, 'JPY', '1500'];
        yield [1234, 'BHD', '1.234'];
    }

    #[DataProvider('amounts')]
    public function testRoundTrips(int $minor, string $currency, string $decimal): void
    {
        self::assertSame($decimal, MinorUnits::toDecimal($minor, $currency));
        self::assertSame($minor, MinorUnits::fromDecimal($decimal, $currency));
    }

    public function testRefusesToRoundAwayPrecision(): void
    {
        $this->expectException(InvalidOrder::class);
        MinorUnits::fromDecimal('10.005', 'ZAR');
    }

    public function testRefusesInvalidCurrency(): void
    {
        $this->expectException(InvalidOrder::class);
        MinorUnits::toDecimal(1, 'rand');
    }
}
