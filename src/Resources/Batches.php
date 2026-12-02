<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet\Resources;

use YouTubeTranscriptNet\Client;
use YouTubeTranscriptNet\YouTubeTranscriptException;

final class Batches
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Start a batch from exactly one of `$items`, `$playlist` or `$channel`: `POST /v1/batch`.
     *
     * This call is never retried automatically, because a repeat would be charged again.
     *
     * @param list<string>|null $items Video links or ids.
     * @return array<string, mixed> The created batch (`id`, `status`, `counts`, ...).
     *
     * @throws YouTubeTranscriptException `INVALID_REQUEST` (status 0, nothing sent) when not exactly one source is given.
     */
    public function create(
        ?array $items = null,
        ?string $playlist = null,
        ?string $channel = null,
        ?string $language = null,
        ?int $limit = null,
        ?string $name = null,
    ): array {
        $given = ($items !== null ? 1 : 0) + ($playlist !== null ? 1 : 0) + ($channel !== null ? 1 : 0);
        if ($given !== 1) {
            throw new YouTubeTranscriptException(0, 'INVALID_REQUEST', 'Pass exactly one of items, playlist or channel.');
        }
        if ($items !== null && $items === []) {
            throw new YouTubeTranscriptException(0, 'INVALID_REQUEST', 'items must contain at least one video.');
        }

        $body = array_filter([
            'items' => $items !== null
                ? array_map(static fn ($item): array => is_array($item) ? $item : ['url' => (string) $item], array_values($items))
                : null,
            'playlist' => $playlist,
            'channel' => $channel,
            'language' => $language,
            'limit' => $limit,
            'name' => $name,
        ], static fn ($v): bool => $v !== null);

        $data = $this->client->decode($this->client->request('POST', '/v1/batch', jsonBody: $body, retry: false));
        $batch = $data['batch'] ?? null;
        if (!is_array($batch)) {
            throw new YouTubeTranscriptException(0, 'INVALID_RESPONSE', 'The server answered without a batch.');
        }

        return $batch;
    }

    /**
     * A batch and its videos: `GET /v1/batch/{batchId}`.
     *
     * @return array<string, mixed> `{batch, items, nextPageToken?}`
     */
    public function get(string $batchId, ?int $maxResults = null, ?string $pageToken = null): array
    {
        return $this->client->decode($this->client->request(
            'GET',
            '/v1/batch/' . rawurlencode($batchId),
            ['maxResults' => $maxResults, 'pageToken' => $pageToken],
            retry: true,
        ));
    }

    /**
     * Poll until `batch.status` is `completed` or `failed`; returns the last {@see get()} result.
     *
     * @throws YouTubeTranscriptException `TIMEOUT` when the batch is still running after `$timeout` seconds.
     */
    public function wait(string $batchId, float $timeout = 1800.0, float $pollInterval = 3.0): array
    {
        $deadline = $this->client->now() + $timeout;

        while (true) {
            try {
                $data = $this->get($batchId);
                $status = is_array($data['batch'] ?? null) ? ($data['batch']['status'] ?? null) : null;
                if ($status === 'completed' || $status === 'failed') {
                    return $data;
                }
                $wait = $pollInterval;
            } catch (YouTubeTranscriptException $e) {
                if ($e->status !== 429) {
                    throw $e;
                }
                // Rate limited while polling: wait as told, then poll again. Not a failure.
                $wait = min($e->retryAfter ?? $pollInterval, 60.0);
            }

            $remaining = $deadline - $this->client->now();
            if ($remaining <= 0) {
                throw self::timeout($batchId, $timeout);
            }
            $this->client->sleep(min($wait, $remaining));
        }
    }

    /**
     * Download a batch's transcripts: `GET /v1/batch/{batchId}/export`. Returns the raw bytes
     * (a zip archive by default).
     *
     * @param string $format `zip`, `csv`, `txt`, `json`, `srt` or `vtt`.
     * @param string|null $files `zip` only: format of each file (`txt`, `srt`, `vtt`, `json`, `csv`).
     */
    public function export(string $batchId, string $format = 'zip', ?string $files = null, ?bool $timestamps = null): string
    {
        $response = $this->client->request(
            'GET',
            '/v1/batch/' . rawurlencode($batchId) . '/export',
            [
                'format' => $format,
                'files' => $files,
                'timestamps' => $timestamps === null ? null : ($timestamps ? 'true' : 'false'),
            ],
            retry: true,
        );

        return $response->body;
    }

    /**
     * Retry a finished batch's failed videos: `POST /v1/batch/{batchId}/retry`. Never retried automatically.
     *
     * @return array<string, mixed> `{batch, retried, credits}`
     */
    public function retry(string $batchId): array
    {
        return $this->client->decode(
            $this->client->request('POST', '/v1/batch/' . rawurlencode($batchId) . '/retry', retry: false),
        );
    }

    /**
     * Delete a batch: `DELETE /v1/library/batches/{batchId}`.
     *
     * @return array<string, mixed> `{removed: true}`
     */
    public function delete(string $batchId): array
    {
        return $this->client->decode(
            $this->client->request('DELETE', '/v1/library/batches/' . rawurlencode($batchId), retry: true),
        );
    }

    private static function timeout(string $batchId, float $timeout): YouTubeTranscriptException
    {
        return new YouTubeTranscriptException(
            0,
            'TIMEOUT',
            sprintf('Batch %s did not finish within %s seconds.', $batchId, rtrim(rtrim(number_format($timeout, 3, '.', ''), '0'), '.')),
            details: ['batchId' => $batchId],
        );
    }
}
