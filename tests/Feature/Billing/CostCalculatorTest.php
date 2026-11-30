<?php

namespace Tests\Feature\Billing;

use App\Billing\CostCalculator;
use App\Billing\Rates;
use Tests\TestCase;

class CostCalculatorTest extends TestCase
{
    private CostCalculator $calculator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->calculator = new CostCalculator;
    }

    public function test_provider_cost_matches_the_worked_example_in_the_pixelforge_docs(): void
    {
        // "The most a generation can cost": 0.373875000 USD.
        $cost = $this->calculator->providerCost([
            'input_text_tokens' => 115,
            'input_image_tokens' => 1530,
            'output_tokens' => 6450,
            'reasoning_tokens' => 8000,
            'total_tokens' => 16095,
        ], Rates::fromQuoted($this->rates()));

        $this->assertSame(373_875_000, $cost);
    }

    public function test_provider_cost_matches_the_usage_example_in_the_pixelforge_docs(): void
    {
        // GET /v1/usage example: 41 text + 3,300 output + 2,950 reasoning tokens = 0.169080000 USD.
        $cost = $this->calculator->providerCost([
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
        ], Rates::fromQuoted($this->rates()));

        $this->assertSame(169_080_000, $cost);
    }

    public function test_the_user_pays_cost_plus_a_25_percent_markup(): void
    {
        $this->assertSame(467_343_750, $this->calculator->charge(373_875_000));
        $this->assertSame(125, $this->calculator->charge(100));
        $this->assertSame(0, $this->calculator->charge(0));
    }

    public function test_a_fraction_of_a_nanodollar_is_rounded_up_never_down(): void
    {
        // 1 x 1.25 = 1.25, 3 x 1.25 = 3.75: both round up.
        $this->assertSame(2, $this->calculator->charge(1));
        $this->assertSame(4, $this->calculator->charge(3));
        // 4 x 1.25 = 5 exactly: no rounding.
        $this->assertSame(5, $this->calculator->charge(4));
    }

    public function test_the_maximum_estimate_matches_the_worked_example_plus_markup(): void
    {
        $estimate = $this->calculator->estimate(
            prompt: str_repeat('a', 400),
            size: '1536x1024',
            quality: 'high',
            referenceImages: 2,
            pricing: $this->pricing(),
        );

        $this->assertSame(467_343_750, $estimate->maximum);
    }

    public function test_the_expected_estimate_uses_the_middle_of_the_reasoning_range(): void
    {
        // 8 characters = 2 text tokens, 1,100 output tokens, (200 + 2,000) / 2 = 1,100 reasoning tokens.
        $estimate = $this->calculator->estimate('12345678', '1024x1024', 'medium', 0, $this->pricing());

        $providerCost = 2 * 5_000 + 1100 * 40_000 + 1100 * 12_500;

        $this->assertSame($this->calculator->charge($providerCost), $estimate->expected);
        $this->assertGreaterThan($estimate->expected, $estimate->maximum);
    }

    public function test_text_tokens_are_counted_in_characters_not_bytes(): void
    {
        // Four characters, twelve bytes: one text token, not three.
        $multibyte = $this->calculator->estimate('日本語の', '1024x1024', 'low', 0, $this->pricing());
        $ascii = $this->calculator->estimate('abcd', '1024x1024', 'low', 0, $this->pricing());

        $this->assertSame($ascii->expected, $multibyte->expected);
    }

    public function test_an_actual_charge_never_exceeds_the_maximum_estimate(): void
    {
        $prompt = str_repeat('word ', 37);
        $estimate = $this->calculator->estimate($prompt, '1024x1536', 'high', 4, $this->pricing());

        // The worst case Pixelforge allows: +15% text tokens and the top of the reasoning range.
        $worst = $this->calculator->providerCost([
            'input_text_tokens' => (int) ceil(ceil(mb_strlen($prompt) / 4) * 1.15),
            'input_image_tokens' => 4 * 765,
            'output_tokens' => 6450,
            'reasoning_tokens' => 8000,
        ], Rates::fromQuoted($this->rates()));

        $this->assertLessThanOrEqual($estimate->maximum, $this->calculator->charge($worst));
    }
}
