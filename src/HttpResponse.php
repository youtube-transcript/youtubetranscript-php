<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

/** A raw HTTP response returned by a {@see Transport}. */
final class HttpResponse
{
    /** @var array<string, string> lower-cased header name => value */
    public readonly array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(
        public readonly int $status,
        array $headers,
        public readonly string $body,
    ) {
        $lower = [];
        foreach ($headers as $name => $value) {
            $lower[strtolower((string) $name)] = (string) $value;
        }
        $this->headers = $lower;
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
