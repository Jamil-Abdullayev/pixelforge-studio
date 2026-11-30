<?php

namespace Tests\Feature\Generations;

use App\Billing\Wallet;
use App\Enums\GenerationStatus;
use App\Generations\GenerationRecorder;
use App\Jobs\PollGeneration;
use App\Jobs\SubmitGeneration;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class SubmitGenerationTest extends TestCase
{
    use RefreshDatabase;

    private function pendingGeneration(): Generation
    {
        return Generation::factory()->for($this->userWithCredits())->create([
            'reference_images' => ['https://example.com/style.png'],
        ]);
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function errorResponse(string $code, int $status, array $headers = []): PromiseInterface
    {
        return Http::response(['error' => ['type' => 'x', 'code' => $code, 'message' => "Pixelforge says: {$code}"]], $status, $headers);
    }

    public function test_it_sends_the_generation_with_an_idempotency_key_and_our_id_as_metadata(): void
    {
        Queue::fake([PollGeneration::class]);
        $generation = $this->pendingGeneration();

        Http::fake(['pixelforge.test/v1/generations' => Http::response(
            $this->remoteGeneration($generation, 'queued', ['id' => 'gen_NEW']), 202,
        )]);

        (new SubmitGeneration($generation->id))->handle(...$this->dependencies());

        Http::assertSent(fn (Request $request): bool => $request->hasHeader('Idempotency-Key', $generation->id)
            && $request->hasHeader('Authorization', 'Bearer pf_test_key')
            && $request['prompt'] === $generation->prompt
            && $request['size'] === '1024x1024'
            && $request['quality'] === 'medium'
            && $request['reference_images'] === ['https://example.com/style.png']
            && $request['metadata'] === ['local_id' => $generation->id]);

        $generation->refresh();

        $this->assertSame(GenerationStatus::Queued, $generation->status);
        $this->assertSame('gen_NEW', $generation->provider_id);
        $this->assertSame($this->rates(), $generation->rates);

        // Polling is scheduled as the fallback for webhooks that never arrive.
        Queue::assertPushed(PollGeneration::class, fn (PollGeneration $job): bool => $job->generationId === $generation->id);
    }

    public function test_a_temporary_rejection_is_retried_after_the_time_pixelforge_asks_for(): void
    {
        $generation = $this->pendingGeneration();

        Http::fake(['*' => $this->errorResponse('concurrency_limit_exceeded', 429, ['Retry-After' => '5'])]);

        $job = (new SubmitGeneration($generation->id))->withFakeQueueInteractions();
        $job->handle(...$this->dependencies());

        // Retry-After (5s) plus a little extra for the first attempt.
        $job->assertReleased(delay: 7);
        $this->assertSame(GenerationStatus::Pending, $generation->refresh()->status);
    }

    public function test_an_overloaded_provider_is_retried(): void
    {
        $generation = $this->pendingGeneration();

        Http::fake(['*' => $this->errorResponse('overloaded', 503, ['Retry-After' => '2'])]);

        $job = (new SubmitGeneration($generation->id))->withFakeQueueInteractions();
        $job->handle(...$this->dependencies());

        $job->assertReleased(delay: 4);
        $this->assertSame(GenerationStatus::Pending, $generation->refresh()->status);
    }

    public function test_a_rejected_prompt_fails_the_generation_for_free(): void
    {
        $generation = $this->pendingGeneration();
        $wallet = app(Wallet::class);

        Http::fake(['*' => $this->errorResponse('content_policy_violation', 400)]);

        $job = (new SubmitGeneration($generation->id))->withFakeQueueInteractions();
        $job->handle(...$this->dependencies());

        $job->assertNotReleased();
        $generation->refresh();

        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame('content_policy_violation', $generation->error_code);
        $this->assertNull($generation->charge);
        $this->assertSame(5_000_000_000, $wallet->balance($generation->user));
        $this->assertSame(0, $wallet->held($generation->user));
    }

    public function test_running_out_of_retry_time_fails_the_generation_for_free(): void
    {
        $generation = $this->pendingGeneration();

        (new SubmitGeneration($generation->id))->failed(null);

        $generation->refresh();

        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertSame('provider_unavailable', $generation->error_code);
        $this->assertNull($generation->charge);
    }

    public function test_a_generation_that_was_already_submitted_is_not_sent_again(): void
    {
        $generation = Generation::factory()->queued()->for($this->userWithCredits())->create();

        Http::fake();

        (new SubmitGeneration($generation->id))->handle(...$this->dependencies());

        Http::assertNothingSent();
    }

    public function test_polling_finishes_a_generation_whose_webhook_never_arrived(): void
    {
        $generation = Generation::factory()->queued()->for($this->userWithCredits())->create();

        Http::fake(["pixelforge.test/v1/generations/{$generation->provider_id}" => Http::response(
            $this->remoteGeneration($generation, 'succeeded'),
        )]);

        (new PollGeneration($generation->id))->handle(...$this->dependencies());

        $generation->refresh();

        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(70_700_000, $generation->charge);
    }

    public function test_polling_checks_again_later_while_the_generation_is_still_running(): void
    {
        Queue::fake();
        $generation = Generation::factory()->queued()->for($this->userWithCredits())->create();

        Http::fake(['*' => Http::response($this->remoteGeneration($generation, 'processing'))]);

        (new PollGeneration($generation->id))->handle(...$this->dependencies());

        $this->assertSame(GenerationStatus::Processing, $generation->refresh()->status);
        Queue::assertPushed(PollGeneration::class, fn (PollGeneration $job): bool => $job->check === 2);
    }

    /**
     * @return array{PixelforgeClient, GenerationRecorder}
     */
    private function dependencies(): array
    {
        return [app(PixelforgeClient::class), app(GenerationRecorder::class)];
    }
}
