<?php

namespace App\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * A thin client for the Pixelforge API.
 *
 * It does not retry. Callers decide whether and when to retry, because the
 * right answer differs: a queued job can wait for Retry-After, a page render cannot.
 */
class PixelforgeClient
{
    /**
     * Published rates and token rules. Cached briefly: they are needed on
     * every keystroke of the estimate, and Pixelforge fixes a generation's
     * rates at creation, so a short cache cannot cause a wrong charge.
     *
     * @return array<string, mixed>
     */
    public function pricing(): array
    {
        return Cache::remember('pixelforge.pricing', now()->addMinutes(5), fn (): array => $this->send(
            fn (PendingRequest $http) => $http->get('/pricing')
        ));
    }

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<string, mixed> the generation object
     */
    public function createGeneration(array $parameters, string $idempotencyKey): array
    {
        return $this->send(fn (PendingRequest $http) => $http
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post('/generations', $parameters));
    }

    /**
     * @return array<string, mixed> the generation object
     */
    public function getGeneration(string $providerId): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get("/generations/{$providerId}"));
    }

    /**
     * What Pixelforge billed this API key, per UTC day.
     *
     * @return array<string, mixed>
     */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('/usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    /**
     * @param  callable(PendingRequest): Response  $request
     * @return array<string, mixed>
     */
    private function send(callable $request): array
    {
        try {
            $response = $request(
                Http::baseUrl((string) config('services.pixelforge.url'))
                    ->withToken((string) config('services.pixelforge.key'))
                    ->acceptJson()
                    ->asJson()
                    ->timeout(15)
            );
        } catch (ConnectionException $exception) {
            throw new PixelforgeException('connection_failed', $exception->getMessage());
        }

        if ($response->successful()) {
            return (array) $response->json();
        }

        $retryAfter = $response->header('Retry-After');

        throw new PixelforgeException(
            errorCode: (string) $response->json('error.code', 'unknown_error'),
            message: (string) $response->json('error.message', 'Pixelforge returned an error.'),
            status: $response->status(),
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }
}
