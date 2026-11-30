<?php

namespace App\Jobs;

use App\Enums\GenerationStatus;
use App\Generations\GenerationRecorder;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Hand a locally saved generation to Pixelforge.
 *
 * Runs on the queue so the user's request returns immediately and so that
 * rate limits, the concurrency limit and overloads can be waited out. Every
 * attempt sends the same Idempotency-Key, so a retry after a timeout or a
 * lost response can never create (or bill) a second generation.
 */
class SubmitGeneration implements ShouldQueue
{
    use Queueable;

    /** Attempts are bounded by time (retryUntil), not by count. */
    public int $tries = 0;

    public function __construct(public readonly string $generationId) {}

    /**
     * Give up after ten minutes. With three generations allowed at once and
     * each taking up to 90 seconds, a queue this long means something is wrong.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(10);
    }

    public function handle(PixelforgeClient $pixelforge, GenerationRecorder $recorder): void
    {
        $generation = Generation::query()->find($this->generationId);

        if (! $generation || $generation->status !== GenerationStatus::Pending) {
            return;
        }

        try {
            $remote = $pixelforge->createGeneration([
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $generation->reference_images,
                'metadata' => ['local_id' => $generation->id],
            ], idempotencyKey: $generation->id);
        } catch (PixelforgeException $exception) {
            if ($exception->isRetryable()) {
                // Wait at least as long as Pixelforge asks, and a little longer on each attempt.
                $this->release(($exception->retryAfter ?? 2) + min($this->attempts() * 2, 30));

                return;
            }

            $recorder->failWithoutProvider($generation, $exception->errorCode, $exception->getMessage());

            return;
        }

        $recorder->sync($generation, $remote);

        // Webhooks are the fast path, but delivery is not guaranteed. Polling is the safety net.
        PollGeneration::dispatch($generation->id)->delay(now()->addSeconds(45));
    }

    public function failed(?Throwable $exception): void
    {
        $generation = Generation::query()->find($this->generationId);

        if ($generation) {
            app(GenerationRecorder::class)->failWithoutProvider(
                $generation,
                'provider_unavailable',
                'Pixelforge had no capacity for this generation. You were not charged; please try again.',
            );
        }
    }
}
