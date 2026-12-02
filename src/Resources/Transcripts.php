<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet\Resources;

use YouTubeTranscriptNet\Client;
use YouTubeTranscriptNet\Job;
use YouTubeTranscriptNet\TranscriptResult;
use YouTubeTranscriptNet\YouTubeTranscriptException;

final class Transcripts
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Get a transcript, waiting for the job when the server answers 202.
     *
     * `$video` is a watch / youtu.be / Shorts link or an 11-character video id, sent to the server unchanged.
     *
     * @param float $timeout Seconds to wait in total for the job.
     * @param float $pollInterval Seconds between job polls.
     *
     * @throws YouTubeTranscriptException `TIMEOUT` (with `jobId`) when the job does not finish in time;
     *         the job's own error code (default `TRANSCRIPT_FAILED`) when it fails.
     */
    public function get(
        string $video,
        ?string $language = null,
        ?string $format = null,
        ?bool $includeTimestamp = null,
        ?bool $sendMetadata = null,
        ?bool $confirmCredits = null,
        float $timeout = 300.0,
        float $pollInterval = 2.0,
    ): TranscriptResult {
        $deadline = $this->client->now() + $timeout;

        $first = $this->post($video, $language, $format, $includeTimestamp, $sendMetadata, $confirmCredits, 10000);

        $data = $first;
        $wait = $pollInterval;
        while (true) {
            $status = $data['status'] ?? null;
            if ($status === 'success') {
                return TranscriptResult::fromArray($data);
            }
            if ($status === 'failed') {
                throw self::jobFailure($data);
            }

            $jobId = isset($data['jobId']) && is_string($data['jobId']) ? $data['jobId'] : null;
            if ($jobId === null) {
                throw new YouTubeTranscriptException(0, 'INVALID_RESPONSE', 'The server answered without a job id or a result.');
            }

            $remaining = $deadline - $this->client->now();
            if ($remaining <= 0) {
                throw self::timeout($jobId, $timeout);
            }
            $this->client->sleep(min($wait, $remaining));

            try {
                $data = $this->jobData($jobId);
                $wait = $pollInterval;
            } catch (YouTubeTranscriptException $e) {
                if ($e->status !== 429) {
                    throw $e;
                }
                // Rate limited while polling: wait as told, then poll again. Not a failure.
                $wait = min($e->retryAfter ?? $pollInterval, 60.0);
                $data = ['status' => 'processing', 'jobId' => $jobId];
            }
        }
    }

    /**
     * Send the request once and return the first answer as it is: a {@see TranscriptResult}
     * (`status: success`) or a {@see Job} (`pending` / `processing`).
     *
     * @param int|null $waitMs How long the server may hold the request (0–10000).
     */
    public function submit(
        string $video,
        ?string $language = null,
        ?string $format = null,
        ?bool $includeTimestamp = null,
        ?bool $sendMetadata = null,
        ?bool $confirmCredits = null,
        ?int $waitMs = null,
    ): TranscriptResult|Job {
        $data = $this->post($video, $language, $format, $includeTimestamp, $sendMetadata, $confirmCredits, $waitMs);

        return ($data['status'] ?? null) === 'success' ? TranscriptResult::fromArray($data) : Job::fromArray($data);
    }

    /** Poll a job once: `GET /v1/transcript/job/{jobId}`. */
    public function job(string $jobId): TranscriptResult|Job
    {
        $data = $this->jobData($jobId);

        return ($data['status'] ?? null) === 'success' ? TranscriptResult::fromArray($data) : Job::fromArray($data);
    }

    /**
     * Video details and caption languages (free): `GET /v1/transcript/info`.
     *
     * @return array<string, mixed>
     */
    public function info(string $video): array
    {
        return $this->client->decode(
            $this->client->request('GET', '/v1/transcript/info', ['url' => $video], retry: true),
        );
    }

    /**
     * List the transcripts in your library: `GET /v1/library/transcripts`.
     *
     * @param string|null $sort `recent`, `oldest` or `title`.
     * @return array<string, mixed> `{transcripts, total, page, pageSize, langs}`
     */
    public function list(
        ?string $q = null,
        ?string $lang = null,
        ?string $sort = null,
        ?int $page = null,
        ?int $pageSize = null,
    ): array {
        return $this->client->decode($this->client->request('GET', '/v1/library/transcripts', [
            'q' => $q,
            'lang' => $lang,
            'sort' => $sort,
            'page' => $page,
            'pageSize' => $pageSize,
        ], retry: true));
    }

    /**
     * Download a library transcript as text.
     *
     * @param string $format `txt`, `srt`, `vtt`, `json` or `md`; `json` is returned as a string too.
     */
    public function download(string $videoId, string $format = 'txt', ?string $language = null): string
    {
        $response = $this->client->request(
            'GET',
            '/v1/library/transcripts/youtube/' . rawurlencode($videoId) . '/download',
            ['format' => $format, 'language' => $language],
            retry: true,
        );

        return $response->body;
    }

    /**
     * Remove a transcript from your library.
     *
     * @return array<string, mixed> `{removed: true}`
     */
    public function delete(string $videoId, ?string $language = null): array
    {
        return $this->client->decode($this->client->request(
            'DELETE',
            '/v1/library/transcripts/youtube/' . rawurlencode($videoId),
            ['language' => $language],
            retry: true,
        ));
    }

    /**
     * POST /v1/transcript with a fresh Idempotency-Key. The key stays the same across automatic retries,
     * so a retried request never charges twice.
     *
     * @return array<string, mixed>
     */
    private function post(
        string $video,
        ?string $language,
        ?string $format,
        ?bool $includeTimestamp,
        ?bool $sendMetadata,
        ?bool $confirmCredits,
        ?int $waitMs,
    ): array {
        $body = array_filter([
            'url' => $video,
            'language' => $language,
            'format' => $format,
            'includeTimestamp' => $includeTimestamp,
            'sendMetadata' => $sendMetadata,
            'confirmCredits' => $confirmCredits,
            'waitMs' => $waitMs,
        ], static fn ($v): bool => $v !== null);

        $response = $this->client->request(
            'POST',
            '/v1/transcript',
            jsonBody: $body,
            extraHeaders: ['Idempotency-Key' => self::uuidV4()],
            retry: true,
        );

        return $this->client->decode($response);
    }

    /** @return array<string, mixed> */
    private function jobData(string $jobId): array
    {
        return $this->client->decode(
            $this->client->request('GET', '/v1/transcript/job/' . rawurlencode($jobId), retry: true),
        );
    }

    /** @param array<string, mixed> $data */
    private static function jobFailure(array $data): YouTubeTranscriptException
    {
        $error = is_array($data['error'] ?? null) ? $data['error'] : [];
        $code = isset($error['code']) && is_string($error['code']) && $error['code'] !== '' ? $error['code'] : 'TRANSCRIPT_FAILED';
        $message = isset($error['message']) && is_string($error['message']) && $error['message'] !== '' ? $error['message'] : 'The transcript job failed.';

        return new YouTubeTranscriptException(
            0,
            $code,
            $message,
            details: $error,
            jobId: isset($data['jobId']) && is_string($data['jobId']) ? $data['jobId'] : null,
        );
    }

    private static function timeout(string $jobId, float $timeout): YouTubeTranscriptException
    {
        return new YouTubeTranscriptException(
            0,
            'TIMEOUT',
            sprintf('The transcript job %s did not finish within %s seconds.', $jobId, rtrim(rtrim(number_format($timeout, 3, '.', ''), '0'), '.')),
            jobId: $jobId,
        );
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
