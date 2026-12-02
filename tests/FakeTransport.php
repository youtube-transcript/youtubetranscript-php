<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet\Tests;

use YouTubeTranscriptNet\HttpRequest;
use YouTubeTranscriptNet\HttpResponse;
use YouTubeTranscriptNet\Transport;
use YouTubeTranscriptNet\YouTubeTranscriptException;

/** Replays queued responses (or exceptions) and records every request. Never touches the network. */
final class FakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];
    /** @var list<HttpResponse|\Throwable> */
    private array $queue = [];

    /** @param array<string, string> $headers */
    public function push(int $status, string|array $body = [], array $headers = []): self
    {
        $this->queue[] = new HttpResponse($status, $headers, is_array($body) ? json_encode($body, JSON_THROW_ON_ERROR) : $body);
        return $this;
    }

    public function pushError(YouTubeTranscriptException $e): self
    {
        $this->queue[] = $e;
        return $this;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->queue === []) {
            throw new \LogicException('FakeTransport: no response queued for ' . $request->method . ' ' . $request->url);
        }
        $next = array_shift($this->queue);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next;
    }

    /** @return array<string, mixed> */
    public function jsonBody(int $index): array
    {
        return json_decode((string) $this->requests[$index]->body, true, 512, JSON_THROW_ON_ERROR);
    }
}
