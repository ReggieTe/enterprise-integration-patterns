<?php

declare(strict_types=1);

namespace Eip\Sync;

/**
 * Money is carried as integer minor units (cents) end to end and only formatted at the edge,
 * so no float ever touches an amount.
 */
final class MinorUnits
{
    /** ISO 4217 exponents that differ from 2. */
    private const EXPONENTS = ['JPY' => 0, 'KRW' => 0, 'BHD' => 3, 'KWD' => 3, 'OMR' => 3, 'TND' => 3];

    public static function exponent(string $currency): int
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new InvalidOrder("Invalid currency code '{$currency}'.");
        }

        return self::EXPONENTS[$currency] ?? 2;
    }

    /** 123456, "ZAR" -> "1234.56"; -5, "ZAR" -> "-0.05" */
    public static function toDecimal(int $minor, string $currency): string
    {
        $exp = self::exponent($currency);
        if ($exp === 0) {
            return (string) $minor;
        }
        $sign = $minor < 0 ? '-' : '';
        $abs = (string) abs($minor);
        $abs = str_pad($abs, $exp + 1, '0', STR_PAD_LEFT);

        return $sign . substr($abs, 0, -$exp) . '.' . substr($abs, -$exp);
    }

    /** "1234.56", "ZAR" -> 123456. Rejects more decimals than the currency has (no silent rounding). */
    public static function fromDecimal(string $amount, string $currency): int
    {
        $exp = self::exponent($currency);
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $amount, $m) !== 1 || strlen($m[3] ?? '') > $exp) {
            throw new InvalidOrder("Amount '{$amount}' is not a valid {$currency} amount.");
        }
        $minor = (int) ($m[2] . str_pad($m[3] ?? '', $exp, '0'));

        return $m[1] === '-' ? -$minor : $minor;
    }
}
