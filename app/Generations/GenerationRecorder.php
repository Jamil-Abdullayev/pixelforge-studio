<?php

namespace App\Generations;

use App\Billing\CostCalculator;
use App\Billing\Rates;
use App\Billing\Wallet;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The single place where a generation's status changes and money is recorded.
 *
 * Pixelforge's view of a generation reaches us three ways: the response to the
 * create request, webhooks, and polling. They can arrive in any order and more
 * than once. All three go through sync(), which locks the row and only ever
 * moves a generation forward, so the outcome is the same whatever the order.
 */
class GenerationRecorder
{
    public function __construct(
        private readonly CostCalculator $calculator,
        private readonly Wallet $wallet,
    ) {}

    /**
     * Bring a generation in line with a generation object from Pixelforge.
     *
     * @param  array<string, mixed>  $remote
     */
    public function sync(Generation $generation, array $remote): void
    {
        DB::transaction(function () use ($generation, $remote): void {
            // Re-read under a row lock: two webhooks for the same generation
            // must be handled one after the other, not side by side.
            $generation = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            $next = GenerationStatus::from((string) $remote['status']);

            // The provider id and rates are known from the first contact and never change.
            $generation->provider_id ??= $remote['id'];
            $generation->rates ??= $remote['rates'];

            if (! $generation->status->canMoveTo($next)) {
                // A duplicate, or an older event arriving late. Nothing to do,
                // and above all nothing to charge again.
                $generation->save();

                return;
            }

            $generation->status = $next;

            match ($next) {
                GenerationStatus::Succeeded => $this->recordSuccess($generation, $remote),
                GenerationStatus::Failed => $this->recordFailure(
                    $generation,
                    (string) ($remote['error']['code'] ?? 'generation_failed'),
                    (string) ($remote['error']['message'] ?? 'The generation failed.'),
                    $remote['completed_at'] ?? null,
                ),
                default => null,
            };

            $generation->save();

            if ($next === GenerationStatus::Succeeded) {
                $this->wallet->chargeFor($generation);
            }
        });
    }

    /**
     * Fail a generation that Pixelforge never accepted (rejected prompt, no capacity, ...).
     * Nothing was created on their side, so nothing is billed on ours.
     */
    public function failWithoutProvider(Generation $generation, string $code, string $message): void
    {
        DB::transaction(function () use ($generation, $code, $message): void {
            $generation = Generation::query()->lockForUpdate()->findOrFail($generation->id);

            if ($generation->status->isFinal()) {
                return;
            }

            $generation->status = GenerationStatus::Failed;
            $this->recordFailure($generation, $code, $message, null);
            $generation->save();
        });
    }

    /**
     * @param  array<string, mixed>  $remote
     */
    private function recordSuccess(Generation $generation, array $remote): void
    {
        $generation->usage = $remote['usage'];
        // Billed at the rates fixed when the generation was created, not today's.
        $generation->provider_cost = $this->calculator->providerCost(
            $remote['usage'],
            Rates::fromQuoted($remote['rates']),
        );
        $generation->charge = $this->calculator->charge($generation->provider_cost);
        $generation->image_url = $remote['image_url'];
        $generation->image_url_expires_at = Carbon::parse($remote['image_url_expires_at']);
        $generation->completed_at = Carbon::parse($remote['completed_at']);
    }

    private function recordFailure(Generation $generation, string $code, string $message, ?string $completedAt): void
    {
        // Failed generations are free: no cost, no charge, and the hold on the balance ends
        // because the generation is no longer active.
        $generation->error_code = $code;
        $generation->error_message = $message;
        $generation->completed_at = $completedAt ? Carbon::parse($completedAt) : now();
    }
}
