<?php

declare(strict_types=1);

namespace Eip\Sync;

/**
 * Maps a commerce `order.placed` payload (contracts/order-placed.v1.schema.json) to an ERP
 * sales order (contracts/erp-sales-order.v1.schema.json).
 *
 * It refuses, rather than "fixes", data that doesn't add up: an ERP document with wrong totals
 * is far more expensive to unwind than a dead-lettered message.
 */
final class OrderMapper
{
    /** @param array<string, string> $skuToItemCode overrides where the ERP item code differs from the SKU */
    public function __construct(private readonly array $skuToItemCode = [])
    {
    }

    /**
     * @param array<string, mixed> $order the `order` object of an order.placed event
     * @return array<string, mixed>
     */
    public function toErpSalesOrder(array $order): array
    {
        $currency = (string) ($order['currency'] ?? '');
        MinorUnits::exponent($currency);
        $lines = $order['lines'] ?? [];
        if (!is_array($lines) || $lines === []) {
            throw new InvalidOrder('Order has no lines.');
        }

        $erpLines = [];
        $linesTotal = 0;
        foreach (array_values($lines) as $i => $line) {
            $qty = self::int($line, 'qty', $i);
            $unit = self::int($line, 'unit_price_minor', $i);
            $row = self::int($line, 'row_total_minor', $i);
            if ($qty <= 0) {
                throw new InvalidOrder("Line {$i}: quantity must be positive.");
            }
            if ($qty * $unit !== $row) {
                throw new InvalidOrder("Line {$i}: qty x unit price ({$qty} x {$unit}) does not equal row total {$row}.");
            }
            $sku = (string) ($line['sku'] ?? '');
            $erpLines[] = [
                'line_no' => $i + 1,
                'item_code' => $this->skuToItemCode[$sku] ?? $sku,
                'quantity' => $qty,
                'unit_price' => MinorUnits::toDecimal($unit, $currency),
                'line_amount' => MinorUnits::toDecimal($row, $currency),
            ];
            $linesTotal += $row;
        }

        $t = $order['totals'] ?? [];
        $subtotal = self::int($t, 'subtotal_minor');
        $discount = self::int($t, 'discount_minor');
        $shipping = self::int($t, 'shipping_minor');
        $tax = self::int($t, 'tax_minor');
        $grand = self::int($t, 'grand_total_minor');
        if ($linesTotal !== $subtotal) {
            throw new InvalidOrder("Lines add up to {$linesTotal}, subtotal says {$subtotal}.");
        }
        if ($subtotal - $discount + $shipping + $tax !== $grand) {
            throw new InvalidOrder("Subtotal - discount + shipping + tax does not equal grand total {$grand}.");
        }

        return [
            'external_reference' => (string) $order['increment_id'],
            'order_date' => (string) $order['created_at'],
            'customer_reference' => (string) ($order['customer']['id'] ?? 'GUEST'),
            'currency' => $currency,
            'lines' => $erpLines,
            'discount_amount' => MinorUnits::toDecimal($discount, $currency),
            'freight_amount' => MinorUnits::toDecimal($shipping, $currency),
            'tax_amount' => MinorUnits::toDecimal($tax, $currency),
            'total_amount' => MinorUnits::toDecimal($grand, $currency),
        ];
    }

    /** @param mixed $data */
    private static function int($data, string $field, ?int $line = null): int
    {
        $value = is_array($data) ? ($data[$field] ?? null) : null;
        if (!is_int($value)) {
            $where = $line === null ? '' : "Line {$line}: ";
            throw new InvalidOrder("{$where}{$field} must be an integer number of minor units.");
        }

        return $value;
    }
}
