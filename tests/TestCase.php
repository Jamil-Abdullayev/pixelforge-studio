<?php

namespace Tests;

use App\Billing\Wallet;
use App\Enums\LedgerEntryType;
use App\Models\Generation;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Testing\TestResponse;

abstract class TestCase extends BaseTestCase
{
    protected const WEBHOOK_SECRET = 'whsec_test_secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.pixelforge.url' => 'https://pixelforge.test/v1',
            'services.pixelforge.key' => 'pf_test_key',
            'services.pixelforge.webhook_secret' => self::WEBHOOK_SECRET,
        ]);
    }

    /**
     * The body of GET /v1/pricing, as documented by Pixelforge.
     *
     * @return array<string, mixed>
     */
    protected function pricing(): array
    {
        return [
            'object' => 'pricing',
            'rates' => $this->rates(),
            'tokens' => [
                'characters_per_text_token' => 4,
                'text_token_variance' => 0.15,
                'per_reference_image' => 765,
                'output' => [
                    'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                    'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                    'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
                ],
                'reasoning' => [
                    'low' => ['min' => 0, 'max' => 500],
                    'medium' => ['min' => 200, 'max' => 2000],
                    'high' => ['min' => 1000, 'max' => 8000],
                ],
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function rates(): array
    {
        return [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ];
    }

    /**
     * A generation object as Pixelforge would return it for one of our generations.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function remoteGeneration(Generation $generation, string $status, array $overrides = []): array
    {
        $succeeded = $status === 'succeeded';
        $failed = $status === 'failed';

        return array_merge([
            'id' => $generation->provider_id ?? 'gen_01TESTTESTTESTTESTTESTTEST',
            'object' => 'generation',
            'status' => $status,
            'prompt' => $generation->prompt,
            'size' => $generation->size,
            'quality' => $generation->quality,
            'reference_images' => $generation->reference_images,
            'metadata' => ['local_id' => $generation->id],
            'image_url' => $succeeded ? 'https://pixelforge.test/images/test.png?signature=abc' : null,
            'image_url_expires_at' => $succeeded ? '2026-12-02T10:00:20Z' : null,
            // 12 text + 1,100 output + 1,000 reasoning tokens = 0.056560000 USD.
            'usage' => $succeeded ? [
                'input_text_tokens' => 12,
                'input_image_tokens' => 0,
                'output_tokens' => 1100,
                'reasoning_tokens' => 1000,
                'total_tokens' => 2112,
            ] : null,
            'rates' => $this->rates(),
            'error' => $failed ? ['code' => 'generation_failed', 'message' => 'The model could not produce an image.'] : null,
            'created_at' => '2026-12-01T10:00:00Z',
            'started_at' => $status === 'queued' ? null : '2026-12-01T10:00:02Z',
            'completed_at' => $succeeded || $failed ? '2026-12-01T10:00:20Z' : null,
        ], $overrides);
    }

    /**
     * Deliver a webhook the way Pixelforge does: raw JSON body, signed with the key's secret.
     *
     * @param  array<string, mixed>  $remote
     */
    protected function deliverWebhook(string $type, array $remote, string $eventId = 'evt_01TEST', ?string $secret = null, ?int $timestamp = null): TestResponse
    {
        $payload = json_encode([
            'id' => $eventId,
            'object' => 'event',
            'type' => $type,
            'created_at' => '2026-12-01T10:00:20Z',
            'data' => ['object' => $remote],
        ], JSON_THROW_ON_ERROR);

        $timestamp ??= time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$payload}", $secret ?? self::WEBHOOK_SECRET);

        return $this->call('POST', '/webhooks/pixelforge', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_PIXELFORGE_SIGNATURE' => "t={$timestamp},v1={$signature}",
            'HTTP_PIXELFORGE_EVENT_ID' => $eventId,
        ], content: $payload);
    }

    protected function userWithCredits(int $dollars = 5): User
    {
        $user = User::factory()->create();

        app(Wallet::class)->credit($user, $dollars * 1_000_000_000, LedgerEntryType::Purchase);

        return $user;
    }
}
