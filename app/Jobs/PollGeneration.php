<?php

namespace App\Jobs;

use App\Generations\GenerationRecorder;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ask Pixelforge for a generation's current state.
 *
 * The safety net for webhooks that never arrive. If the generation is still
 * running it checks again later, with growing gaps so a stuck generation does
 * not eat into the 60 requests per minute the account is allowed.
 */
class PollGeneration implements ShouldQueue
{
    use Queueable;

    /**
     * About two hours. Pixelforge finishes within 90 seconds, so this is far
     * beyond any real generation. It is deliberately generous: giving up
     * marks the generation failed and free, and that must not happen to a
     * generation Pixelforge then completes and bills.
     */
    private const MAX_CHECKS = 60;

    public function __construct(
        public readonly string $generationId,
        public readonly int $check = 1,
    ) {}

    public function handle(PixelforgeClient $pixelforge, GenerationRecorder $recorder): void
    {
        $generation = Generation::query()->find($this->generationId);

        // Usually a webhook has already finished the job and there is nothing to do.
        if (! $generation || $generation->status->isFinal() || ! $generation->provider_id) {
            return;
        }

        try {
            $recorder->sync($generation, $pixelforge->getGeneration($generation->provider_id));
        } catch (PixelforgeException $exception) {
            if (! $exception->isRetryable()) {
                throw $exception;
            }
        }

        if ($generation->refresh()->status->isFinal()) {
            return;
        }

        if ($this->check >= self::MAX_CHECKS) {
            $recorder->failWithoutProvider(
                $generation,
                'timed_out',
                'Pixelforge did not finish this generation in time. You were not charged.',
            );

            return;
        }

        // 30s, 60s, 90s, then every two minutes.
        self::dispatch($this->generationId, $this->check + 1)
            ->delay(now()->addSeconds(min(30 * $this->check, 120)));
    }
}
