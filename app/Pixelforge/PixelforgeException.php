<?php

namespace App\Pixelforge;

use RuntimeException;

/**
 * An error response from Pixelforge, or a failure to reach it at all.
 */
class PixelforgeException extends RuntimeException
{
    /** Codes that are worth retrying: nothing was created and the cause is temporary. */
    private const RETRYABLE = ['rate_limit_exceeded', 'concurrency_limit_exceeded', 'overloaded', 'connection_failed'];

    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 0,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public function isRetryable(): bool
    {
        return in_array($this->errorCode, self::RETRYABLE, true) || $this->status >= 500;
    }
}
