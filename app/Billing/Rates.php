<?php

namespace App\Billing;

use InvalidArgumentException;

/**
 * Pixelforge's price per token for each kind of token, in nanodollars.
 *
 * Pixelforge quotes rates in dollars per 1M tokens ("5.00"). One token at
 * $1.00 per 1M costs exactly 1,000 nanodollars, so a quoted rate converts to
 * a whole number of nanodollars per token as long as it has at most three
 * decimal places. A finer rate is refused rather than rounded: silently
 * rounding a price is how billing drifts away from the provider's records.
 */
final readonly class Rates
{
    public const TOKEN_TYPES = ['input_text_tokens', 'input_image_tokens', 'output_tokens', 'reasoning_tokens'];

    private const NANOS_PER_TOKEN_AT_ONE_DOLLAR_PER_MILLION = 1_000;

    /**
     * @param  array<string, int>  $nanosPerToken
     */
    private function __construct(private array $nanosPerToken) {}

    /**
     * @param  array<string, string>  $quoted  dollars per 1M tokens, as Pixelforge returns them
     */
    public static function fromQuoted(array $quoted): self
    {
        $nanosPerToken = [];

        foreach (self::TOKEN_TYPES as $type) {
            if (! isset($quoted[$type])) {
                throw new InvalidArgumentException("Missing rate for {$type}.");
            }

            $nanosPerToken[$type] = self::quotedToNanosPerToken((string) $quoted[$type]);
        }

        return new self($nanosPerToken);
    }

    public function for(string $tokenType): int
    {
        return $this->nanosPerToken[$tokenType];
    }

    private static function quotedToNanosPerToken(string $dollarsPerMillion): int
    {
        // "$x per 1M tokens" in nanodollars per 1M tokens, divided by 1M tokens.
        $nanosPerMillionTokens = Money::fromDecimal($dollarsPerMillion);

        if ($nanosPerMillionTokens % 1_000_000 !== 0) {
            throw new InvalidArgumentException(
                "Rate {$dollarsPerMillion} is finer than a nanodollar per token and cannot be billed exactly."
            );
        }

        return intdiv($nanosPerMillionTokens, 1_000_000);
    }
}
