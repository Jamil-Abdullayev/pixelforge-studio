/**
 * Format an exact decimal dollar string from the server for display.
 *
 * The amount stays a string the whole way: it is never parsed into a float,
 * so what is shown is exactly what was recorded. Trailing zeros are dropped,
 * but at least two decimals are kept: "0.072200000" becomes "$0.0722".
 */
export function formatUsd(decimal: string): string {
    const negative = decimal.startsWith('-');
    const [whole, fraction = ''] = decimal.replace('-', '').split('.');
    const trimmed = fraction.replace(/0+$/, '').padEnd(2, '0');

    return `${negative ? '-' : ''}$${whole}.${trimmed}`;
}

/**
 * Compare two exact decimal strings with the same number of decimals.
 * Used only to decide whether a price fits in the balance, not for arithmetic.
 */
export function isLessThan(a: string, b: string): boolean {
    const toNanos = (value: string): bigint => {
        const negative = value.startsWith('-');
        const [whole, fraction = ''] = value.replace('-', '').split('.');
        const nanos = BigInt(whole) * BigInt(1_000_000_000) + BigInt(fraction.padEnd(9, '0').slice(0, 9));

        return negative ? -nanos : nanos;
    };

    return toNanos(a) < toNanos(b);
}
