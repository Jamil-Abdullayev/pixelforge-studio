<?php

namespace App\Billing;

/**
 * What a generation is likely to cost the user, and the most it can cost.
 *
 * All amounts are what the user pays (provider cost plus markup), in nanodollars.
 */
final readonly class Estimate
{
    public function __construct(
        public int $expected,
        public int $maximum,
    ) {}

    /**
     * @return array{expected: string, maximum: string}
     */
    public function toArray(): array
    {
        return [
            'expected' => Money::toDecimal($this->expected),
            'maximum' => Money::toDecimal($this->maximum),
        ];
    }
}
