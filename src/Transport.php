<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

/**
 * Sends one HTTP request. Inject your own implementation (or a fake in tests)
 * through the `transport` argument of {@see Client}.
 */
interface Transport
{
    /**
     * Return the response for any HTTP status (including 4xx / 5xx).
     *
     * @throws YouTubeTranscriptException with code `NETWORK_ERROR` when the connection fails,
     *         or `TIMEOUT` when `$request->timeout` seconds pass.
     */
    public function send(HttpRequest $request): HttpResponse;
}
