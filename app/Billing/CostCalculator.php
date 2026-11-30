<?php

namespace App\Billing;

use InvalidArgumentException;

class CostCalculator
{
    /**
     * What Pixelforge bills for a finished generation, in nanodollars.
     *
     * @param  array<string, int>  $usage  token counts, as Pixelforge reports them
     */
    public function providerCost(array $usage, Rates $rates): int
    {
        $cost = 0;

        foreach (Rates::TOKEN_TYPES as $type) {
            $cost += (int) ($usage[$type] ?? 0) * $rates->for($type);
        }

        return $cost;
    }

    /**
     * What the user pays for a given provider cost: cost plus the markup.
     *
     * A 25% markup on a whole number of nanodollars can land on a fraction of
     * one. That remainder is rounded up, so the charge never falls below
     * cost plus markup. The most this can add is one nanodollar.
     */
    public function charge(int $providerCost): int
    {
        $markupPercent = (int) config('billing.markup_percent');

        return intdiv($providerCost * (100 + $markupPercent) + 99, 100);
    }

    /**
     * Estimate the charge before submitting, from Pixelforge's published token rules.
     *
     * Output and reference-image tokens are exact. Text tokens are within a
     * published variance of ceil(characters / 4), and reasoning tokens fall in
     * a published range per quality. "Expected" uses the text estimate and the
     * middle of the reasoning range; "maximum" uses the top of both.
     *
     * @param  array<string, mixed>  $pricing  the body of GET /v1/pricing
     */
    public function estimate(string $prompt, string $size, string $quality, int $referenceImages, array $pricing): Estimate
    {
        $tokens = $pricing['tokens'];
        $rates = Rates::fromQuoted($pricing['rates']);

        if (! isset($tokens['output'][$quality][$size], $tokens['reasoning'][$quality])) {
            throw new InvalidArgumentException("No published token counts for {$quality} {$size}.");
        }

        $textTokens = (int) ceil(mb_strlen($prompt) / (int) $tokens['characters_per_text_token']);
        // 0.15 becomes 1500 basis points so the upper bound is computed with integers only.
        $varianceBasisPoints = (int) round((float) $tokens['text_token_variance'] * 10_000);
        $maxTextTokens = intdiv($textTokens * (10_000 + $varianceBasisPoints) + 9_999, 10_000);

        $reasoning = $tokens['reasoning'][$quality];

        $fixed = [
            'input_image_tokens' => $referenceImages * (int) $tokens['per_reference_image'],
            'output_tokens' => (int) $tokens['output'][$quality][$size],
        ];

        $expected = $this->providerCost($fixed + [
            'input_text_tokens' => $textTokens,
            'reasoning_tokens' => intdiv((int) $reasoning['min'] + (int) $reasoning['max'], 2),
        ], $rates);

        $maximum = $this->providerCost($fixed + [
            'input_text_tokens' => $maxTextTokens,
            'reasoning_tokens' => (int) $reasoning['max'],
        ], $rates);

        return new Estimate($this->charge($expected), $this->charge($maximum));
    }
}
