<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

/**
 * The single error type thrown by the SDK.
 *
 * PHP's built-in `Exception::$code` is an integer, so the API error code
 * (for example `INVALID_VIDEO`) lives in `$errorCode` / `getErrorCode()`.
 */
class YouTubeTranscriptException extends \RuntimeException
{
    /** True for 429, 5xx and NETWORK_ERROR. */
    public readonly bool $retryable;

    /**
     * @param int $status HTTP status; 0 for errors raised locally (network, timeout, validation).
     * @param string $errorCode Server `error.code`, or `HTTP_<status>`, `NETWORK_ERROR`, `TIMEOUT`, ...
     * @param string|null $requestId Value of the `X-Request-Id` response header.
     * @param float|null $retryAfter Seconds from the `Retry-After` header.
     * @param array<string, mixed> $details The server `error` object as received (`availableLanguages`, `creditsRequired`, ...).
     * @param string|null $jobId Set when a transcript job timed out or failed.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $requestId = null,
        public readonly ?float $retryAfter = null,
        public readonly array $details = [],
        public readonly ?string $jobId = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->retryable = $status === 429 || $status >= 500 || $errorCode === 'NETWORK_ERROR';
    }

    public function getErrorCode(): string
    {
        return $this->errorCode;
    }

    public function getStatus(): int
    {
        return $this->status;
    }
}
