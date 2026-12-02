<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

use YouTubeTranscriptNet\Resources\Account;
use YouTubeTranscriptNet\Resources\Batches;
use YouTubeTranscriptNet\Resources\Transcripts;

/**
 * YouTubeTranscript.net API client.
 *
 *     $client = new Client(apiKey: 'ytt_...');
 *     $result = $client->transcripts->get('jNQXAC9IVRw', language: 'en');
 */
final class Client
{
    public const VERSION = '0.1.1';
    public const DEFAULT_BASE_URL = 'https://api.youtubetranscript.net';

    private const MAX_RETRY_AFTER = 60.0;

    public readonly Transcripts $transcripts;
    public readonly Batches $batches;
    public readonly Account $account;

    private readonly string $apiKey;
    private readonly string $baseUrl;
    private readonly float $timeout;
    private readonly int $maxRetries;
    private readonly Transport $transport;
    /** @var callable(float): void */
    private $sleeper;
    /** @var callable(): float */
    private $clock;

    /**
     * @param string|null $apiKey API key; defaults to the `YTT_API_KEY` environment variable.
     * @param string|null $baseUrl Defaults to `YTT_BASE_URL`, then `https://api.youtubetranscript.net`.
     * @param float $timeout Seconds allowed for one HTTP request.
     * @param int $maxRetries Automatic retries for safe requests (see README).
     * @param Transport|null $transport Replace the HTTP layer (tests, proxies, custom curl options).
     * @param (callable(float): void)|null $sleeper Replace `usleep` (tests).
     * @param (callable(): float)|null $clock Replace `microtime(true)` (tests).
     *
     * @throws YouTubeTranscriptException `API_KEY_REQUIRED` when no key is given and `YTT_API_KEY` is empty.
     */
    public function __construct(
        ?string $apiKey = null,
        ?string $baseUrl = null,
        float $timeout = 60.0,
        int $maxRetries = 2,
        ?Transport $transport = null,
        ?callable $sleeper = null,
        ?callable $clock = null,
    ) {
        $apiKey = self::firstNonEmpty($apiKey, self::env('YTT_API_KEY'));
        if ($apiKey === null) {
            throw new YouTubeTranscriptException(
                0,
                'API_KEY_REQUIRED',
                'No API key. Pass apiKey: to the client or set the YTT_API_KEY environment variable.',
            );
        }
        $baseUrl = self::firstNonEmpty($baseUrl, self::env('YTT_BASE_URL')) ?? self::DEFAULT_BASE_URL;

        $this->apiKey = $apiKey;
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = $timeout;
        $this->maxRetries = max(0, $maxRetries);
        $this->transport = $transport ?? new CurlTransport();
        $this->sleeper = $sleeper ?? static function (float $seconds): void {
            if ($seconds > 0) {
                usleep((int) round($seconds * 1_000_000));
            }
        };
        $this->clock = $clock ?? static fn (): float => microtime(true);

        $this->transcripts = new Transcripts($this);
        $this->batches = new Batches($this);
        $this->account = new Account($this);
    }

    /** Hide the key from var_dump / print_r. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl, 'timeout' => $this->timeout, 'maxRetries' => $this->maxRetries];
    }

    /**
     * Send one API request, retrying when allowed. Returns the response body of a 2xx answer.
     *
     * @internal Used by the resource classes.
     *
     * @param array<string, scalar|null> $query
     * @param array<string, mixed>|null $jsonBody
     * @param array<string, string> $extraHeaders
     * @param bool $retry Whether a retryable failure may be retried (GET, DELETE, idempotent POST).
     */
    public function request(
        string $method,
        string $path,
        array $query = [],
        ?array $jsonBody = null,
        array $extraHeaders = [],
        bool $retry = false,
    ): HttpResponse {
        $url = $this->baseUrl . $path;
        $query = array_filter($query, static fn ($v): bool => $v !== null);
        if ($query !== []) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'User-Agent' => 'youtubetranscript-net-php/' . self::VERSION,
            'Accept' => 'application/json',
        ];
        $body = null;
        if ($jsonBody !== null) {
            $body = json_encode($jsonBody, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $headers['Content-Type'] = 'application/json';
        }
        $headers = array_merge($headers, $extraHeaders);

        $httpRequest = new HttpRequest($method, $url, $headers, $body, $this->timeout);

        for ($attempt = 0;; $attempt++) {
            try {
                $response = $this->transport->send($httpRequest);
                if ($response->status >= 200 && $response->status < 300) {
                    return $response;
                }
                throw self::errorFromResponse($response);
            } catch (YouTubeTranscriptException $e) {
                if (!$retry || !$e->retryable || $attempt >= $this->maxRetries) {
                    throw $e;
                }
                $this->sleep(self::retryDelay($e, $attempt));
            }
        }
    }

    /**
     * Decode a JSON response body into an array.
     *
     * @internal
     * @return array<string, mixed>
     */
    public function decode(HttpResponse $response): array
    {
        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new YouTubeTranscriptException(
                $response->status,
                'INVALID_RESPONSE',
                'The server answered with a body that is not valid JSON.',
                $response->header('x-request-id'),
                previous: $e,
            );
        }
        if (!is_array($data)) {
            throw new YouTubeTranscriptException(
                $response->status,
                'INVALID_RESPONSE',
                'The server answered with an unexpected JSON value.',
                $response->header('x-request-id'),
            );
        }
        return $data;
    }

    /** @internal */
    public function sleep(float $seconds): void
    {
        ($this->sleeper)($seconds);
    }

    /** @internal */
    public function now(): float
    {
        return ($this->clock)();
    }

    /** Build the exception for a non-2xx response. */
    private static function errorFromResponse(HttpResponse $response): YouTubeTranscriptException
    {
        $code = 'HTTP_' . $response->status;
        $message = 'HTTP ' . $response->status;
        $details = [];

        $decoded = json_decode($response->body, true);
        if (is_array($decoded) && is_array($decoded['error'] ?? null)) {
            $details = $decoded['error'];
            if (isset($details['code']) && is_string($details['code']) && $details['code'] !== '') {
                $code = $details['code'];
            }
            if (isset($details['message']) && is_string($details['message']) && $details['message'] !== '') {
                $message = $details['message'];
            }
        } else {
            $snippet = trim(mb_substr($response->body, 0, 200));
            if ($snippet !== '') {
                $message .= ': ' . $snippet;
            }
        }

        $retryAfter = $response->header('retry-after');

        return new YouTubeTranscriptException(
            $response->status,
            $code,
            $message,
            $response->header('x-request-id'),
            $retryAfter !== null && is_numeric($retryAfter) ? (float) $retryAfter : null,
            $details,
        );
    }

    private static function retryDelay(YouTubeTranscriptException $e, int $attempt): float
    {
        if ($e->retryAfter !== null) {
            return min(max($e->retryAfter, 0.0), self::MAX_RETRY_AFTER);
        }
        return 0.5 * (2 ** $attempt) + random_int(0, 250) / 1000;
    }

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return $value === false ? null : $value;
    }

    private static function firstNonEmpty(?string ...$values): ?string
    {
        foreach ($values as $value) {
            if ($value !== null && trim($value) !== '') {
                return trim($value);
            }
        }
        return null;
    }
}
