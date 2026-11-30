<?php

namespace App\Billing;

use InvalidArgumentException;

/**
 * Money is stored and calculated as whole nanodollars (1 USD = 1,000,000,000).
 *
 * Pixelforge bills in fractions of a cent and publishes costs with nine
 * decimal places, so a nanodollar is the smallest amount that can occur.
 * Keeping every amount as an integer means there is no floating point
 * anywhere in the billing path and sums always reconcile exactly.
 */
final class Money
{
    public const NANOS_PER_DOLLAR = 1_000_000_000;

    private const DECIMALS = 9;

    /**
     * Parse an exact decimal dollar string such as "0.046125000".
     */
    public static function fromDecimal(string $dollars): int
    {
        if (! preg_match('/^(\d+)(?:\.(\d+))?$/', $dollars, $matches)) {
            throw new InvalidArgumentException("Not a decimal dollar amount: {$dollars}");
        }

        $fraction = $matches[2] ?? '';

        if (strlen(rtrim($fraction, '0')) > self::DECIMALS) {
            throw new InvalidArgumentException("More precise than a nanodollar: {$dollars}");
        }

        return (int) $matches[1] * self::NANOS_PER_DOLLAR
            + (int) str_pad(substr($fraction, 0, self::DECIMALS), self::DECIMALS, '0');
    }

    /**
     * Format as an exact decimal string with nine decimal places, the same
     * shape Pixelforge uses, e.g. 46125000 => "0.046125000".
     */
    public static function toDecimal(int $nanos): string
    {
        $sign = $nanos < 0 ? '-' : '';
        $nanos = abs($nanos);

        return sprintf(
            '%s%d.%09d',
            $sign,
            intdiv($nanos, self::NANOS_PER_DOLLAR),
            $nanos % self::NANOS_PER_DOLLAR,
        );
    }

    /**
     * For messages shown to people: exact, but without trailing zeros, e.g. "0.046125" or "5.00".
     */
    public static function format(int $nanos): string
    {
        [$whole, $fraction] = explode('.', self::toDecimal($nanos));

        return $whole.'.'.str_pad(rtrim($fraction, '0'), 2, '0');
    }

    public static function fromDollars(int $dollars): int
    {
        return $dollars * self::NANOS_PER_DOLLAR;
    }
}
