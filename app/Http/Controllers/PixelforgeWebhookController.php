<?php

namespace App\Http\Controllers;

use App\Generations\GenerationRecorder;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class PixelforgeWebhookController extends Controller
{
    /** Signatures older than this are rejected, so a captured request cannot be replayed later. */
    private const TOLERANCE_SECONDS = 300;

    public function __invoke(Request $request, GenerationRecorder $recorder): Response
    {
        // Verified against the raw body, before any JSON decoding.
        $payload = $request->getContent();

        if (! $this->hasValidSignature($payload, (string) $request->header('Pixelforge-Signature'))) {
            return response('Invalid Pixelforge signature.', 400);
        }

        $event = json_decode($payload, true);

        if (! is_array($event) || ! isset($event['id'], $event['type'])) {
            return response('Malformed event.', 400);
        }

        $remote = $event['data']['object'] ?? null;

        if (! str_starts_with((string) $event['type'], 'generation.') || ! is_array($remote)) {
            // "ping" and any event type we do not act on: acknowledge so it is not retried.
            return response()->noContent();
        }

        try {
            // Recording the event and applying it happen in one transaction.
            // If applying fails, the event is not marked as seen and
            // Pixelforge's retry gets a clean second chance.
            DB::transaction(function () use ($event, $remote, $recorder): void {
                WebhookEvent::query()->create([
                    'event_id' => $event['id'],
                    'type' => $event['type'],
                    'provider_generation_id' => $remote['id'] ?? null,
                    'payload' => $event,
                ]);

                if ($generation = $this->findGeneration($remote)) {
                    $recorder->sync($generation, $remote);
                }
            });
        } catch (UniqueConstraintViolationException) {
            // This event id was already handled: a duplicate delivery. Acknowledge and do nothing.
        }

        return response()->noContent();
    }

    private function hasValidSignature(string $payload, string $header): bool
    {
        $parts = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
            $parts[trim($key)] = $value;
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $expected = hash_hmac('sha256', "{$timestamp}.{$payload}", (string) config('services.pixelforge.webhook_secret'));

        return hash_equals($expected, $parts['v1'] ?? '')
            && abs(time() - $timestamp) <= self::TOLERANCE_SECONDS;
    }

    /**
     * Match by our own id first. It is sent as metadata on creation, so it
     * works even for a webhook that arrives before the create request has
     * returned and before we know Pixelforge's id.
     *
     * @param  array<string, mixed>  $remote
     */
    private function findGeneration(array $remote): ?Generation
    {
        $localId = $remote['metadata']['local_id'] ?? null;

        if (is_string($localId) && preg_match('/^[0-9a-f-]{36}$/i', $localId)) {
            return Generation::query()->find($localId);
        }

        return Generation::query()->where('provider_id', $remote['id'] ?? '')->first();
    }
}
