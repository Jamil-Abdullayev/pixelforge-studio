<?php

namespace Tests\Feature\Generations;

use App\Billing\Wallet;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\WebhookEvent;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WebhookTest extends TestCase
{
    use RefreshDatabase;

    /** 12 x 5,000 + 1,100 x 40,000 + 1,000 x 12,500 nanodollars. */
    private const PROVIDER_COST = 56_560_000;

    /** Provider cost plus 25%. */
    private const CHARGE = 70_700_000;

    private function queuedGeneration(): Generation
    {
        return Generation::factory()->queued()->for($this->userWithCredits())->create();
    }

    public function test_a_succeeded_event_records_the_exact_cost_and_charges_the_user_once(): void
    {
        $generation = $this->queuedGeneration();

        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($generation, 'succeeded'))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(self::PROVIDER_COST, $generation->provider_cost);
        $this->assertSame(self::CHARGE, $generation->charge);
        $this->assertNotNull($generation->image_url);
        $this->assertSame('2026-12-01 10:00:20', $generation->completed_at->toDateTimeString());

        $this->assertSame(5_000_000_000 - self::CHARGE, app(Wallet::class)->balance($generation->user));
        $this->assertSame(0, app(Wallet::class)->held($generation->user));
    }

    public function test_the_same_event_delivered_twice_is_recorded_once(): void
    {
        $generation = $this->queuedGeneration();
        $remote = $this->remoteGeneration($generation, 'succeeded');

        $this->deliverWebhook('generation.succeeded', $remote, 'evt_same')->assertNoContent();
        $this->deliverWebhook('generation.succeeded', $remote, 'evt_same')->assertNoContent();

        $this->assertSame(1, WebhookEvent::query()->count());
        $this->assertSame(1, LedgerEntry::query()->where('generation_id', $generation->id)->count());
        $this->assertSame(5_000_000_000 - self::CHARGE, app(Wallet::class)->balance($generation->user));
    }

    public function test_a_resent_event_with_a_new_id_does_not_charge_again(): void
    {
        $generation = $this->queuedGeneration();
        $remote = $this->remoteGeneration($generation, 'succeeded');

        $this->deliverWebhook('generation.succeeded', $remote, 'evt_first')->assertNoContent();
        $this->deliverWebhook('generation.succeeded', $remote, 'evt_second')->assertNoContent();

        $this->assertSame(1, LedgerEntry::query()->where('generation_id', $generation->id)->count());
        $this->assertSame(self::CHARGE, $generation->refresh()->charge);
    }

    public function test_a_late_processing_event_does_not_move_a_finished_generation_back(): void
    {
        $generation = $this->queuedGeneration();

        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($generation, 'succeeded'), 'evt_done');
        $this->deliverWebhook('generation.processing', $this->remoteGeneration($generation, 'processing'), 'evt_late')
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(self::CHARGE, $generation->charge);
    }

    public function test_a_failed_event_after_success_changes_nothing(): void
    {
        $generation = $this->queuedGeneration();

        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($generation, 'succeeded'), 'evt_done');
        $this->deliverWebhook('generation.failed', $this->remoteGeneration($generation, 'failed'), 'evt_odd');

        $generation->refresh();

        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertNull($generation->error_code);
        $this->assertSame(1, LedgerEntry::query()->where('generation_id', $generation->id)->count());
    }

    public function test_a_failed_generation_costs_nothing_and_releases_the_hold(): void
    {
        $generation = $this->queuedGeneration();
        $wallet = app(Wallet::class);

        $this->assertSame($generation->maximum_charge, $wallet->held($generation->user));

        $this->deliverWebhook('generation.failed', $this->remoteGeneration($generation, 'failed'))->assertNoContent();

        $generation->refresh();

        $this->assertSame(GenerationStatus::Failed, $generation->status);
        $this->assertNull($generation->charge);
        $this->assertNull($generation->provider_cost);
        $this->assertSame('generation_failed', $generation->error_code);
        $this->assertSame(5_000_000_000, $wallet->balance($generation->user));
        $this->assertSame(0, $wallet->held($generation->user));
        $this->assertSame(0, LedgerEntry::query()->where('generation_id', $generation->id)->count());
    }

    public function test_a_webhook_that_arrives_before_the_create_request_returned_is_matched_by_our_own_id(): void
    {
        // Still pending locally: Pixelforge's id is not known yet.
        $generation = Generation::factory()->for($this->userWithCredits())->create();

        $this->deliverWebhook('generation.processing', $this->remoteGeneration($generation, 'processing', ['id' => 'gen_EARLY']))
            ->assertNoContent();

        $generation->refresh();

        $this->assertSame(GenerationStatus::Processing, $generation->status);
        $this->assertSame('gen_EARLY', $generation->provider_id);
    }

    public function test_events_can_arrive_in_any_order_and_end_in_the_same_state(): void
    {
        $generation = Generation::factory()->for($this->userWithCredits())->create();

        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($generation, 'succeeded'), 'evt_3');
        $this->deliverWebhook('generation.processing', $this->remoteGeneration($generation, 'processing'), 'evt_2');
        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($generation, 'succeeded'), 'evt_3');

        $generation->refresh();

        $this->assertSame(GenerationStatus::Succeeded, $generation->status);
        $this->assertSame(self::CHARGE, $generation->charge);
        $this->assertSame(1, LedgerEntry::query()->where('generation_id', $generation->id)->count());
    }

    public function test_a_request_with_a_wrong_signature_is_rejected(): void
    {
        $generation = $this->queuedGeneration();

        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($generation, 'succeeded'), secret: 'whsec_wrong')
            ->assertBadRequest();

        $this->assertSame(GenerationStatus::Queued, $generation->refresh()->status);
        $this->assertSame(0, WebhookEvent::query()->count());
    }

    public function test_a_request_without_a_signature_is_rejected(): void
    {
        $this->postJson('/webhooks/pixelforge', ['id' => 'evt_1', 'type' => 'ping'])->assertBadRequest();
    }

    public function test_an_old_signature_is_rejected_so_requests_cannot_be_replayed(): void
    {
        $generation = $this->queuedGeneration();

        $this->deliverWebhook(
            'generation.succeeded',
            $this->remoteGeneration($generation, 'succeeded'),
            timestamp: time() - 600,
        )->assertBadRequest();

        $this->assertNull($generation->refresh()->charge);
    }

    public function test_a_ping_is_acknowledged(): void
    {
        $payload = json_encode(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'data' => []]);
        $timestamp = time();

        $this->call('POST', '/webhooks/pixelforge', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1=".hash_hmac('sha256', "{$timestamp}.{$payload}", self::WEBHOOK_SECRET),
        ], content: $payload)->assertNoContent();
    }

    public function test_an_event_for_an_unknown_generation_is_acknowledged_and_ignored(): void
    {
        $unknown = Generation::factory()->make(['id' => '00000000-0000-0000-0000-000000000000']);

        $this->deliverWebhook('generation.succeeded', $this->remoteGeneration($unknown, 'succeeded'))
            ->assertNoContent();

        $this->assertSame(0, LedgerEntry::query()->count());
    }
}
