# YouTubeTranscript.net for PHP

Official PHP client for the [YouTubeTranscript.net API](https://youtubetranscript.net/api): get a YouTube video's transcript, run batches over many videos, a playlist or a channel, and manage your transcript library.

- PHP 8.1 or newer
- Runtime needs only `ext-curl` and `ext-json`
- No other dependencies

## Installation

```bash
composer require youtubetranscript-net/youtubetranscript-net
```

Create an API key in your account on youtubetranscript.net (it needs a [subscription or a credit pack](https://youtubetranscript.net/pricing)), then either pass it to the client or export it:

```bash
export YTT_API_KEY="ytt_..."
```

## Quick start

```php
<?php

require __DIR__ . '/vendor/autoload.php';

use YouTubeTranscriptNet\Client;

$client = new Client(apiKey: getenv('YTT_API_KEY'));

$result = $client->transcripts->get('https://youtu.be/jNQXAC9IVRw', language: 'en');

echo $result->transcript->title, "\n";
foreach ($result->transcript->segments as $segment) {
    printf("[%.1f] %s\n", $segment->start, $segment->text);
}
```

`$video` accepts a watch link, a `youtu.be` link, a Shorts link or an 11-character video id. The SDK sends it to the server unchanged.

## Client options

All arguments are optional.

| Argument | Default | Meaning |
|---|---|---|
| `apiKey` | `YTT_API_KEY` environment variable | API key. If neither is set, the constructor throws `API_KEY_REQUIRED` and sends nothing. |
| `baseUrl` | `YTT_BASE_URL`, then `https://api.youtubetranscript.net` | API root. A trailing `/` is removed. |
| `timeout` | `60.0` | Seconds allowed for one HTTP request. |
| `maxRetries` | `2` | Automatic retries, see [Retries](#retries). |
| `transport` | curl | Your own `YouTubeTranscriptNet\Transport` implementation. |

Every request carries `Authorization: Bearer <key>`, `User-Agent: youtubetranscript-net-php/0.1.1` and `Accept: application/json`.

## Methods

### `$client->transcripts`

| Method | Description |
|---|---|
| `get($video, language:, format:, includeTimestamp:, sendMetadata:, confirmCredits:, timeout: 300, pollInterval: 2)` | `POST /v1/transcript`, then polls the job while the server answers `202`. Returns a `TranscriptResult`. Throws `TIMEOUT` (with `jobId`) when the job takes longer than `timeout` seconds. |
| `submit($video, ..., waitMs:)` | Sends the request once and returns the first answer as it is: a `TranscriptResult` (`status` is `success`) or a `Job` (`pending` / `processing`). |
| `job($jobId)` | `GET /v1/transcript/job/{jobId}`. Returns a `TranscriptResult` or a `Job`. |
| `info($video)` | Video details and caption languages. Free. Returns an array. |
| `list(q:, lang:, sort:, page:, pageSize:)` | Your library. Returns `['transcripts' => ..., 'total' => ..., 'page' => ..., 'pageSize' => ..., 'langs' => ...]`. |
| `download($videoId, $format = 'txt', $language = null)` | A library transcript as a string. `format` is `txt`, `srt`, `vtt`, `json` or `md`. |
| `delete($videoId, $language = null)` | Removes a transcript from your library. Returns `['removed' => true]`. |

`language` is a comma-separated priority list: BCP-47 caption languages (`en`, `pt-BR`), `auto`, `asr` or `asr-<code>`. `format` is `json` (default) or `text`.

```php
// Plain text with [m:ss] prefixes
$result = $client->transcripts->get('jNQXAC9IVRw', format: 'text');
echo $result->text;

// Submit now, collect later
$first = $client->transcripts->submit('jNQXAC9IVRw');
if ($first instanceof YouTubeTranscriptNet\Job) {
    do {
        sleep(2);
        $next = $client->transcripts->job($first->jobId);
    } while ($next instanceof YouTubeTranscriptNet\Job && $next->status !== 'failed');
}

// Save an SRT file
file_put_contents('zoo.srt', $client->transcripts->download('jNQXAC9IVRw', 'srt'));
```

#### `TranscriptResult`

Public read-only properties: `status`, `jobId`, `language`, `format`, `cached`, `lengthSeconds`, `lengthText`, `transcript`, `text` (when `format` is `text`), `metadata` (array or `null`) and `raw` (the whole decoded JSON, for fields the SDK does not model).

`transcript` has `platform`, `externalId`, `lang`, `origin`, `title`, `channel`, `durationSec` and `segments`, a list of objects with `text`, `start` and `duration`. Unknown fields in responses are ignored.

### `$client->batches`

| Method | Description |
|---|---|
| `create(items:, playlist:, channel:, language:, limit:, name:)` | Starts a batch. Give **exactly one** of `items` (a list of links or ids), `playlist` or `channel`; otherwise it throws `INVALID_REQUEST` locally. Returns the batch array. |
| `get($batchId, maxResults:, pageToken:)` | Returns `['batch' => ..., 'items' => ..., 'nextPageToken' => ...]`. |
| `wait($batchId, timeout: 1800, pollInterval: 3)` | Polls `get` until `batch.status` is `completed` or `failed` and returns the last result. Throws `TIMEOUT` on expiry. |
| `export($batchId, $format = 'zip', files:, timestamps:)` | The export as a string of raw bytes (a zip archive by default). |
| `retry($batchId)` | Retries the failed videos. Returns `['batch' => ..., 'retried' => ..., 'credits' => ...]`. |
| `delete($batchId)` | Returns `['removed' => true]`. |

```php
$batch = $client->batches->create(items: [
    'https://www.youtube.com/watch?v=jNQXAC9IVRw',
    'https://youtu.be/9bZkp7q19f0',
]);

$done = $client->batches->wait($batch['id']);
file_put_contents('batch.zip', $client->batches->export($batch['id']));
$client->batches->delete($batch['id']);
```

### `$client->account`

| Method | Description |
|---|---|
| `usage()` | Credits and limits: `['credits' => ['balance', 'freeToday', 'available', 'hasPurchased'], 'batch' => ['itemsPerJob'], 'limits' => ...]`. |

## Error handling

Every failure throws `YouTubeTranscriptNet\YouTubeTranscriptException` (a `RuntimeException`).

| Property | Meaning |
|---|---|
| `status` | HTTP status. `0` for errors raised locally. |
| `errorCode` | Server `error.code` such as `INVALID_VIDEO` or `INSUFFICIENT_CREDITS`. Otherwise `HTTP_<status>` for a non-JSON answer, `NETWORK_ERROR`, `TIMEOUT`, `API_KEY_REQUIRED` or `INVALID_REQUEST`. Also available as `getErrorCode()`. PHP already uses `$code` for an integer, so the API code has its own name. |
| `getMessage()` | Human-readable message. |
| `requestId` | Value of the `X-Request-Id` response header. Quote it when you contact support. |
| `retryAfter` | Seconds from the `Retry-After` header, or `null`. |
| `details` | The server's `error` object as received, for example `availableLanguages` or `creditsRequired`. |
| `retryable` | `true` for `429`, `5xx` and `NETWORK_ERROR`. |
| `jobId` | Set when a transcript job timed out or failed. |

```php
use YouTubeTranscriptNet\YouTubeTranscriptException;

try {
    $result = $client->transcripts->get('https://www.youtube.com/watch?v=xxxxxxxxxxx');
} catch (YouTubeTranscriptException $e) {
    echo $e->status, ' ', $e->errorCode, ' ', $e->getMessage(), "\n";
    if ($e->errorCode === 'NO_TRANSCRIPT') {
        print_r($e->details['availableLanguages'] ?? []);
    }
}
```

When a transcript job fails, `get()` throws the job's own error code, or `TRANSCRIPT_FAILED` if the server gave none.

## Retries

The client retries only when the failure is `retryable` (`429`, `5xx`, `NETWORK_ERROR`) and the request is safe to repeat, up to `maxRetries` times (default 2; `0` turns retries off):

| Request | Retried? |
|---|---|
| `GET`, `DELETE` | Yes |
| `POST /v1/transcript` (`get`, `submit`) | Yes. Each call generates an `Idempotency-Key` (UUID v4) and every retry of that call reuses the same key, so you are never charged twice. |
| `POST /v1/batch` (`batches->create`) | No. A repeat could be charged again. |
| `POST /v1/batch/{id}/retry` (`batches->retry`) | No. |

Wait time before a retry: the `Retry-After` value (at most 60 seconds), or `0.5 s × 2^attempt` plus 0–250 ms of jitter. A request timeout (`TIMEOUT`) is not retried.

While `transcripts->get()` and `batches->wait()` poll, a `429` makes them wait for `Retry-After` and continue; it does not count as a failure.

## Custom HTTP layer and tests

HTTP goes through the `YouTubeTranscriptNet\Transport` interface. Inject your own to add proxies or custom curl options, or a fake in tests:

```php
use YouTubeTranscriptNet\{Client, HttpRequest, HttpResponse, Transport};

final class StubTransport implements Transport
{
    public function send(HttpRequest $request): HttpResponse
    {
        return new HttpResponse(200, [], '{"credits":{"available":5}}');
    }
}

$client = new Client(apiKey: 'ytt_test', transport: new StubTransport());
```

A transport returns the response for every HTTP status and throws `YouTubeTranscriptException` with code `NETWORK_ERROR` or `TIMEOUT` when the connection fails.

## Development

```bash
composer install
vendor/bin/phpunit                    # unit tests, no network

YTT_API_KEY=ytt_... YTT_BASE_URL=https://api.youtubetranscript.net php examples/e2e.php
```

## License

MIT
