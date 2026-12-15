<?php

declare(strict_types=1);

namespace Eip\Tests\Unit;

use Eip\Sync\InvalidOrder;
use Eip\Sync\OrderMapper;
use Eip\Tests\Fixtures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrderMapperTest extends TestCase
{
    public function testMapsTheExampleOrder(): void
    {
        self::assertSame(Fixtures::json('examples/erp-sales-order.json'), (new OrderMapper())->toErpSalesOrder(Fixtures::order()));
    }

    public function testTranslatesSkusToErpItemCodes(): void
    {
        $erp = (new OrderMapper(['TEE-ORG-M' => 'APP-000912']))->toErpSalesOrder(Fixtures::order());

        self::assertSame(['MUG-BLK-350', 'APP-000912'], array_column($erp['lines'], 'item_code'));
    }

    public function testGuestOrdersGetTheGuestCustomer(): void
    {
        self::assertSame('GUEST', (new OrderMapper())->toErpSalesOrder(Fixtures::order(['customer' => ['id' => null]]))['customer_reference']);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalid(): iterable
    {
        yield 'grand total off by one cent' => [['totals' => ['grand_total_minor' => 78554]], 'grand total'];
        yield 'subtotal disagrees with lines' => [['totals' => ['subtotal_minor' => 64600]], 'subtotal'];
        yield 'row total is not qty x price' => [['lines' => [0 => ['row_total_minor' => 29700]]], 'Line 0'];
        yield 'float amount' => [['lines' => [0 => ['unit_price_minor' => 149.0]]], 'integer'];
        yield 'zero quantity' => [['lines' => [0 => ['qty' => 0, 'row_total_minor' => 0]]], 'quantity'];
        yield 'bad currency' => [['currency' => 'R'], 'currency'];
        yield 'no lines' => [['lines' => []], 'no lines'];
    }

    #[DataProvider('invalid')]
    public function testRefusesOrdersThatDoNotAddUp(array $changes, string $reason): void
    {
        $order = Fixtures::order();
        if (array_key_exists('lines', $changes) && $changes['lines'] === []) {
            $order['lines'] = [];
        } else {
            $order = array_replace_recursive($order, $changes);
        }

        $this->expectException(InvalidOrder::class);
        $this->expectExceptionMessage($reason);
        (new OrderMapper())->toErpSalesOrder($order);
    }
}
