<?php

namespace Tests\Unit\Billing;

use App\Billing\Money;
use App\Billing\Rates;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    #[DataProvider('amounts')]
    public function test_decimal_strings_convert_to_nanodollars_and_back(string $decimal, int $nanos): void
    {
        $this->assertSame($nanos, Money::fromDecimal($decimal));
        $this->assertSame($decimal, Money::toDecimal($nanos));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function amounts(): array
    {
        return [
            'zero' => ['0.000000000', 0],
            'one nanodollar' => ['0.000000001', 1],
            'a Pixelforge cost' => ['0.046125000', 46_125_000],
            'the documented maximum' => ['0.373875000', 373_875_000],
            'whole dollars' => ['25.000000000', 25_000_000_000],
        ];
    }

    public function test_short_decimal_strings_are_accepted(): void
    {
        $this->assertSame(5_000_000_000, Money::fromDecimal('5.00'));
        $this->assertSame(12_500_000_000, Money::fromDecimal('12.5'));
        $this->assertSame(7_000_000_000, Money::fromDecimal('7'));
    }

    public function test_amounts_finer_than_a_nanodollar_are_refused_not_rounded(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromDecimal('0.0000000001');
    }

    public function test_floats_and_garbage_are_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::fromDecimal('1e-9');
    }

    public function test_display_format_drops_trailing_zeros_but_keeps_cents(): void
    {
        $this->assertSame('0.046125', Money::format(46_125_000));
        $this->assertSame('5.00', Money::format(5_000_000_000));
        $this->assertSame('0.10', Money::format(100_000_000));
    }

    public function test_quoted_rates_become_whole_nanodollars_per_token(): void
    {
        $rates = Rates::fromQuoted([
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ]);

        $this->assertSame(5_000, $rates->for('input_text_tokens'));
        $this->assertSame(10_000, $rates->for('input_image_tokens'));
        $this->assertSame(40_000, $rates->for('output_tokens'));
        $this->assertSame(12_500, $rates->for('reasoning_tokens'));
    }

    public function test_a_rate_that_cannot_be_billed_exactly_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Rates::fromQuoted([
            'input_text_tokens' => '5.0001',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ]);
    }

    public function test_a_missing_rate_is_refused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        Rates::fromQuoted(['input_text_tokens' => '5.00']);
    }
}
