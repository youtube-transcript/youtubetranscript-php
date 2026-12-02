<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet\Tests;

use PHPUnit\Framework\TestCase;
use YouTubeTranscriptNet\Client;
use YouTubeTranscriptNet\Job;
use YouTubeTranscriptNet\TranscriptResult;
use YouTubeTranscriptNet\YouTubeTranscriptException;

final class ClientTest extends TestCase
{
    private FakeTransport $transport;
    /** @var list<float> */
    private array $sleeps = [];
    private float $now = 1000.0;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->sleeps = [];
        $this->now = 1000.0;
        putenv('YTT_API_KEY');
        putenv('YTT_BASE_URL');
    }

    protected function tearDown(): void
    {
        putenv('YTT_API_KEY');
        putenv('YTT_BASE_URL');
    }

    /** @param array<string, mixed> $options */
    private function client(array $options = []): Client
    {
        return new Client(
            apiKey: $options['apiKey'] ?? 'ytt_test_key',
            baseUrl: $options['baseUrl'] ?? 'http://api.test',
            timeout: $options['timeout'] ?? 60.0,
            maxRetries: $options['maxRetries'] ?? 2,
            transport: $this->transport,
            sleeper: function (float $seconds): void {
                $this->sleeps[] = $seconds;
                $this->now += $seconds;
            },
            clock: fn (): float => $this->now,
        );
    }

    /** @param array<string, mixed> $extra */
    private function success(array $extra = []): array
    {
        return array_merge([
            'status' => 'success',
            'jobId' => '11111111-1111-4111-8111-111111111111',
            'cached' => false,
            'language' => 'en',
            'format' => 'json',
            'lengthSeconds' => 19,
            'lengthText' => '0:19',
            'transcript' => [
                'platform' => 'youtube',
                'externalId' => 'jNQXAC9IVRw',
                'lang' => 'en',
                'origin' => 'caption',
                'title' => 'Me at the zoo',
                'channel' => 'jawed',
                'durationSec' => 19,
                'segments' => [['text' => 'All right, so here we are', 'start' => 1.2, 'duration' => 2.1]],
            ],
            'futureField' => 'ignored',
        ], $extra);
    }

    private function error(string $code, string $message = 'boom', array $extra = []): array
    {
        return ['error' => array_merge(['code' => $code, 'message' => $message], $extra)];
    }

    // ---- construction -------------------------------------------------

    public function testMissingKeyFailsBeforeAnyRequest(): void
    {
        try {
            new Client(transport: $this->transport);
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('API_KEY_REQUIRED', $e->errorCode);
            $this->assertSame(0, $e->status);
            $this->assertCount(0, $this->transport->requests);
        }
    }

    public function testKeyAndBaseUrlFallBackToEnvironment(): void
    {
        putenv('YTT_API_KEY=ytt_env_key');
        putenv('YTT_BASE_URL=http://env.test/');
        $this->transport->push(200, ['credits' => ['available' => 5]]);
        $client = new Client(transport: $this->transport);
        $client->account->usage();

        $this->assertSame('http://env.test/v1/usage', $this->transport->requests[0]->url);
        $this->assertSame('Bearer ytt_env_key', $this->transport->requests[0]->header('Authorization'));
    }

    public function testExplicitArgumentsBeatEnvironmentAndTrailingSlashIsRemoved(): void
    {
        putenv('YTT_API_KEY=ytt_env_key');
        putenv('YTT_BASE_URL=http://env.test');
        $this->transport->push(200, []);
        $client = new Client(apiKey: 'ytt_arg', baseUrl: 'http://arg.test///', transport: $this->transport);
        $client->account->usage();

        $this->assertSame('http://arg.test/v1/usage', $this->transport->requests[0]->url);
        $this->assertSame('Bearer ytt_arg', $this->transport->requests[0]->header('Authorization'));
    }

    public function testDefaultBaseUrl(): void
    {
        $this->transport->push(200, []);
        (new Client(apiKey: 'k', transport: $this->transport))->account->usage();
        $this->assertSame('https://api.youtubetranscript.net/v1/usage', $this->transport->requests[0]->url);
    }

    public function testKeyIsNotLeakedByDebugOutput(): void
    {
        $client = $this->client(['apiKey' => 'ytt_secret_value']);
        $this->assertStringNotContainsString('ytt_secret_value', print_r($client, true));
        ob_start();
        var_dump($client);
        $this->assertStringNotContainsString('ytt_secret_value', (string) ob_get_clean());
    }

    // ---- headers ------------------------------------------------------

    public function testGetHeaders(): void
    {
        $this->transport->push(200, ['credits' => ['available' => 5]]);
        $this->client()->account->usage();

        $request = $this->transport->requests[0];
        $this->assertSame('GET', $request->method);
        $this->assertSame('Bearer ytt_test_key', $request->header('Authorization'));
        $this->assertSame('youtubetranscript-net-php/0.1.0', $request->header('User-Agent'));
        $this->assertSame('application/json', $request->header('Accept'));
        $this->assertNull($request->header('Content-Type'));
        $this->assertNull($request->body);
        $this->assertSame(60.0, $request->timeout);
    }

    public function testPostHeadersAndBody(): void
    {
        $this->transport->push(200, $this->success());
        $this->client()->transcripts->get('https://youtu.be/jNQXAC9IVRw', language: 'en', format: 'json', includeTimestamp: false, sendMetadata: true, confirmCredits: true);

        $request = $this->transport->requests[0];
        $this->assertSame('POST', $request->method);
        $this->assertSame('http://api.test/v1/transcript', $request->url);
        $this->assertSame('application/json', $request->header('Content-Type'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', (string) $request->header('Idempotency-Key'));
        $this->assertSame([
            'url' => 'https://youtu.be/jNQXAC9IVRw',
            'language' => 'en',
            'format' => 'json',
            'includeTimestamp' => false,
            'sendMetadata' => true,
            'confirmCredits' => true,
            'waitMs' => 10000,
        ], $this->transport->jsonBody(0));
    }

    public function testTimeoutOptionReachesTransport(): void
    {
        $this->transport->push(200, []);
        $this->client(['timeout' => 7.5])->account->usage();
        $this->assertSame(7.5, $this->transport->requests[0]->timeout);
    }

    // ---- error mapping ------------------------------------------------

    public function testServerErrorIsMapped(): void
    {
        $this->transport->push(404, $this->error('NO_TRANSCRIPT', 'No captions', ['availableLanguages' => ['en', 'de']]), ['X-Request-Id' => 'req-1']);
        try {
            $this->client()->transcripts->info('abc');
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame(404, $e->status);
            $this->assertSame('NO_TRANSCRIPT', $e->errorCode);
            $this->assertSame('NO_TRANSCRIPT', $e->getErrorCode());
            $this->assertSame('No captions', $e->getMessage());
            $this->assertSame('req-1', $e->requestId);
            $this->assertNull($e->retryAfter);
            $this->assertSame(['en', 'de'], $e->details['availableLanguages']);
            $this->assertFalse($e->retryable);
        }
        $this->assertCount(1, $this->transport->requests, '404 is not retried');
    }

    public function testRateLimitErrorCarriesRetryAfterAndIsRetryable(): void
    {
        $this->transport->push(429, $this->error('RATE_LIMITED', 'slow down'), ['Retry-After' => '7']);
        try {
            $this->client(['maxRetries' => 0])->account->usage();
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame(429, $e->status);
            $this->assertSame(7.0, $e->retryAfter);
            $this->assertTrue($e->retryable);
        }
    }

    public function testNonJsonErrorBodyUsesHttpStatusCode(): void
    {
        $this->transport->push(502, '<html>Bad gateway</html>');
        try {
            $this->client(['maxRetries' => 0])->account->usage();
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('HTTP_502', $e->errorCode);
            $this->assertSame(502, $e->status);
            $this->assertTrue($e->retryable);
            $this->assertStringContainsString('Bad gateway', $e->getMessage());
        }
    }

    public function testClientErrorsAreNotRetryableAndServerErrorsAre(): void
    {
        foreach ([400 => false, 401 => false, 402 => false, 409 => false, 429 => true, 500 => true, 503 => true] as $status => $expected) {
            $this->transport->push($status, $this->error('X'));
            try {
                $this->client(['maxRetries' => 0])->account->usage();
                $this->fail('expected exception');
            } catch (YouTubeTranscriptException $e) {
                $this->assertSame($expected, $e->retryable, "status $status");
            }
        }
    }

    public function testInvalidJsonOnSuccessIsAnError(): void
    {
        $this->transport->push(200, 'not json');
        $this->expectException(YouTubeTranscriptException::class);
        $this->expectExceptionMessage('not valid JSON');
        $this->client()->account->usage();
    }

    // ---- retry rules --------------------------------------------------

    public function testGetIsRetriedOnServerErrorWithBackoff(): void
    {
        $this->transport->push(503, $this->error('UNAVAILABLE'))->push(500, $this->error('INTERNAL'))->push(200, ['credits' => ['available' => 3]]);
        $usage = $this->client()->account->usage();

        $this->assertSame(3, $usage['credits']['available']);
        $this->assertCount(3, $this->transport->requests);
        $this->assertCount(2, $this->sleeps);
        $this->assertGreaterThanOrEqual(0.5, $this->sleeps[0]);
        $this->assertLessThanOrEqual(0.75, $this->sleeps[0]);
        $this->assertGreaterThanOrEqual(1.0, $this->sleeps[1]);
        $this->assertLessThanOrEqual(1.25, $this->sleeps[1]);
    }

    public function testRetryAfterIsUsedAndCappedAtSixtySeconds(): void
    {
        $this->transport->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '3'])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '500'])
            ->push(200, []);
        $this->client()->account->usage();

        $this->assertSame([3.0, 60.0], $this->sleeps);
    }

    public function testRetriesStopAfterMaxRetries(): void
    {
        $this->transport->push(503, $this->error('A'))->push(503, $this->error('B'))->push(503, $this->error('C'))->push(200, []);
        try {
            $this->client(['maxRetries' => 2])->account->usage();
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('C', $e->errorCode);
        }
        $this->assertCount(3, $this->transport->requests);
    }

    public function testMaxRetriesZeroDisablesRetries(): void
    {
        $this->transport->push(503, $this->error('A'))->push(200, []);
        try {
            $this->client(['maxRetries' => 0])->account->usage();
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException) {
        }
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame([], $this->sleeps);
    }

    public function testNetworkErrorIsRetriedButTimeoutIsNot(): void
    {
        $this->transport->pushError(new YouTubeTranscriptException(0, 'NETWORK_ERROR', 'connection reset'))->push(200, []);
        $this->client()->account->usage();
        $this->assertCount(2, $this->transport->requests);

        $this->transport = new FakeTransport();
        $this->transport->pushError(new YouTubeTranscriptException(0, 'TIMEOUT', 'timed out'))->push(200, []);
        try {
            $this->client()->account->usage();
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('TIMEOUT', $e->errorCode);
            $this->assertFalse($e->retryable);
        }
        $this->assertCount(1, $this->transport->requests);
    }

    public function testDeleteIsRetried(): void
    {
        $this->transport->push(500, $this->error('INTERNAL'))->push(200, ['removed' => true]);
        $result = $this->client()->transcripts->delete('jNQXAC9IVRw');

        $this->assertTrue($result['removed']);
        $this->assertCount(2, $this->transport->requests);
        $this->assertSame('DELETE', $this->transport->requests[1]->method);
    }

    public function testTranscriptPostIsRetriedWithTheSameIdempotencyKey(): void
    {
        $this->transport->push(503, $this->error('UNAVAILABLE'))->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '1'])->push(200, $this->success());
        $client = $this->client();
        $client->transcripts->get('jNQXAC9IVRw');

        $this->assertCount(3, $this->transport->requests);
        $keys = array_map(static fn ($r) => $r->header('Idempotency-Key'), $this->transport->requests);
        $this->assertNotNull($keys[0]);
        $this->assertSame([$keys[0], $keys[0]], [$keys[1], $keys[2]]);

        // A new call gets a new key.
        $this->transport->push(200, $this->success());
        $client->transcripts->get('jNQXAC9IVRw');
        $this->assertNotSame($keys[0], $this->transport->requests[3]->header('Idempotency-Key'));
    }

    public function testSubmitIsRetriedWithTheSameIdempotencyKey(): void
    {
        $this->transport->pushError(new YouTubeTranscriptException(0, 'NETWORK_ERROR', 'reset'))->push(202, ['status' => 'pending', 'jobId' => 'j1']);
        $this->client()->transcripts->submit('jNQXAC9IVRw');

        $this->assertCount(2, $this->transport->requests);
        $this->assertSame(
            $this->transport->requests[0]->header('Idempotency-Key'),
            $this->transport->requests[1]->header('Idempotency-Key'),
        );
    }

    public function testBatchCreateAndRetryAreNeverRetried(): void
    {
        $this->transport->push(503, $this->error('UNAVAILABLE'))->push(200, ['batch' => ['id' => 'b']]);
        try {
            $this->client()->batches->create(items: ['jNQXAC9IVRw']);
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame(503, $e->status);
        }
        $this->assertCount(1, $this->transport->requests);
        $this->assertNull($this->transport->requests[0]->header('Idempotency-Key'));

        $this->transport = new FakeTransport();
        $this->transport->pushError(new YouTubeTranscriptException(0, 'NETWORK_ERROR', 'reset'))->push(200, []);
        try {
            $this->client()->batches->retry('b1');
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('NETWORK_ERROR', $e->errorCode);
        }
        $this->assertCount(1, $this->transport->requests);
        $this->assertSame([], $this->sleeps);
    }

    // ---- transcripts --------------------------------------------------

    public function testGetReturnsImmediateResult(): void
    {
        $this->transport->push(200, $this->success());
        $result = $this->client()->transcripts->get('jNQXAC9IVRw');

        $this->assertInstanceOf(TranscriptResult::class, $result);
        $this->assertSame('success', $result->status);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $result->jobId);
        $this->assertSame('en', $result->language);
        $this->assertSame('json', $result->format);
        $this->assertFalse($result->cached);
        $this->assertSame(19, $result->lengthSeconds);
        $this->assertSame('0:19', $result->lengthText);
        $this->assertNull($result->text);
        $this->assertNull($result->metadata);
        $this->assertSame('Me at the zoo', $result->transcript?->title);
        $this->assertSame('youtube', $result->transcript->platform);
        $this->assertSame('jNQXAC9IVRw', $result->transcript->externalId);
        $this->assertSame(19, $result->transcript->durationSec);
        $this->assertCount(1, $result->transcript->segments);
        $this->assertSame(1.2, $result->transcript->segments[0]->start);
        $this->assertSame(2.1, $result->transcript->segments[0]->duration);
        $this->assertSame('ignored', $result->raw['futureField']);
        $this->assertSame([], $this->sleeps);
    }

    public function testGetTextFormat(): void
    {
        $this->transport->push(200, ['status' => 'success', 'language' => 'en', 'format' => 'text', 'text' => '[0:01] hello', 'metadata' => ['title' => 'T']]);
        $result = $this->client()->transcripts->get('jNQXAC9IVRw', format: 'text', sendMetadata: true);

        $this->assertSame('[0:01] hello', $result->text);
        $this->assertNull($result->transcript);
        $this->assertSame(['title' => 'T'], $result->metadata);
    }

    public function testGetPollsAccepted202UntilSuccess(): void
    {
        $this->transport
            ->push(202, ['status' => 'pending', 'jobId' => 'job-1'])
            ->push(200, ['status' => 'processing', 'jobId' => 'job-1', 'stage' => 'asr'])
            ->push(200, $this->success());
        $result = $this->client()->transcripts->get('jNQXAC9IVRw', pollInterval: 2.0);

        $this->assertSame('success', $result->status);
        $this->assertCount(3, $this->transport->requests);
        $this->assertSame('GET', $this->transport->requests[1]->method);
        $this->assertSame('http://api.test/v1/transcript/job/job-1', $this->transport->requests[1]->url);
        $this->assertSame([2.0, 2.0], $this->sleeps);
    }

    public function testGetThrowsJobErrorCode(): void
    {
        $this->transport
            ->push(202, ['status' => 'pending', 'jobId' => 'job-1'])
            ->push(200, ['status' => 'failed', 'jobId' => 'job-1', 'error' => ['code' => 'NO_TRANSCRIPT', 'message' => 'No captions']]);
        try {
            $this->client()->transcripts->get('jNQXAC9IVRw');
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('NO_TRANSCRIPT', $e->errorCode);
            $this->assertSame('No captions', $e->getMessage());
            $this->assertSame('job-1', $e->jobId);
        }
    }

    public function testGetThrowsDefaultCodeWhenJobFailsWithoutOne(): void
    {
        $this->transport
            ->push(202, ['status' => 'pending', 'jobId' => 'job-1'])
            ->push(200, ['status' => 'failed', 'jobId' => 'job-1']);
        try {
            $this->client()->transcripts->get('jNQXAC9IVRw');
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('TRANSCRIPT_FAILED', $e->errorCode);
        }
    }

    public function testGetTimesOutWithJobId(): void
    {
        $this->transport->push(202, ['status' => 'pending', 'jobId' => 'job-1']);
        for ($i = 0; $i < 10; $i++) {
            $this->transport->push(200, ['status' => 'processing', 'jobId' => 'job-1']);
        }
        try {
            $this->client()->transcripts->get('jNQXAC9IVRw', timeout: 5.0, pollInterval: 2.0);
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('TIMEOUT', $e->errorCode);
            $this->assertSame('job-1', $e->jobId);
            $this->assertSame(0, $e->status);
        }
        $this->assertSame([2.0, 2.0, 1.0], $this->sleeps);
        $this->assertLessThanOrEqual(5.0, array_sum($this->sleeps));
    }

    public function testGetKeepsPollingThroughRateLimit(): void
    {
        $this->transport
            ->push(202, ['status' => 'pending', 'jobId' => 'job-1'])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '4'])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '4'])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '4'])
            ->push(200, $this->success());
        $result = $this->client()->transcripts->get('jNQXAC9IVRw');

        $this->assertSame('success', $result->status);
        // First poll: GET retried twice inside the request (sleeps 4, 4); third 429 surfaces and is waited out.
        $this->assertSame([2.0, 4.0, 4.0, 4.0], $this->sleeps);
    }

    public function testPollingErrorsOtherThan429Propagate(): void
    {
        $this->transport
            ->push(202, ['status' => 'pending', 'jobId' => 'job-1'])
            ->push(404, $this->error('NO_TRANSCRIPT', 'Job not found'));
        $this->expectException(YouTubeTranscriptException::class);
        $this->client()->transcripts->get('jNQXAC9IVRw');
    }

    public function testApiErrorFromPostPropagates(): void
    {
        $this->transport->push(400, $this->error('INVALID_VIDEO', 'bad'), ['X-Request-Id' => 'r9']);
        try {
            $this->client()->transcripts->get('https://www.youtube.com/watch?v=xxxxxxxxxxx');
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame(400, $e->status);
            $this->assertSame('INVALID_VIDEO', $e->errorCode);
            $this->assertSame('r9', $e->requestId);
        }
    }

    public function testSubmitReturnsJobOrResultUnchangedAndOmitsWaitMsByDefault(): void
    {
        $this->transport->push(202, ['status' => 'processing', 'jobId' => 'job-9', 'stage' => 'queued']);
        $job = $this->client()->transcripts->submit('jNQXAC9IVRw');
        $this->assertInstanceOf(Job::class, $job);
        $this->assertSame('processing', $job->status);
        $this->assertSame('job-9', $job->jobId);
        $this->assertSame('queued', $job->stage);
        $this->assertArrayNotHasKey('waitMs', $this->transport->jsonBody(0));

        $this->transport->push(200, $this->success());
        $result = $this->client()->transcripts->submit('jNQXAC9IVRw', waitMs: 0);
        $this->assertInstanceOf(TranscriptResult::class, $result);
        $this->assertSame(0, $this->transport->jsonBody(1)['waitMs']);
        $this->assertSame([], $this->sleeps);
    }

    public function testJobReturnsRawStateWithoutPolling(): void
    {
        $this->transport->push(200, ['status' => 'processing', 'jobId' => 'job-1']);
        $job = $this->client()->transcripts->job('job-1');
        $this->assertInstanceOf(Job::class, $job);
        $this->assertCount(1, $this->transport->requests);

        $this->transport->push(200, $this->success());
        $this->assertInstanceOf(TranscriptResult::class, $this->client()->transcripts->job('job-1'));
    }

    public function testInfoListDownloadDelete(): void
    {
        $client = $this->client();

        $this->transport->push(200, ['title' => 'Me at the zoo']);
        $this->assertSame('Me at the zoo', $client->transcripts->info('https://www.youtube.com/watch?v=jNQXAC9IVRw')['title']);
        $this->assertSame(
            'http://api.test/v1/transcript/info?url=https%3A%2F%2Fwww.youtube.com%2Fwatch%3Fv%3DjNQXAC9IVRw',
            $this->transport->requests[0]->url,
        );

        $this->transport->push(200, ['transcripts' => [], 'total' => 0, 'page' => 1, 'pageSize' => 5, 'langs' => []]);
        $client->transcripts->list(q: 'zoo', sort: 'title', page: 2, pageSize: 5);
        $this->assertSame('http://api.test/v1/library/transcripts?q=zoo&sort=title&page=2&pageSize=5', $this->transport->requests[1]->url);

        $this->transport->push(200, "1\n00:00:01,000 --> 00:00:02,000\nhi\n", ['Content-Type' => 'application/x-subrip']);
        $srt = $client->transcripts->download('jNQXAC9IVRw', 'srt', 'en');
        $this->assertStringContainsString('-->', $srt);
        $this->assertSame('http://api.test/v1/library/transcripts/youtube/jNQXAC9IVRw/download?format=srt&language=en', $this->transport->requests[2]->url);

        $this->transport->push(200, '{"a":1}');
        $this->assertSame('{"a":1}', $client->transcripts->download('jNQXAC9IVRw', 'json'));

        $this->transport->push(200, ['removed' => true]);
        $client->transcripts->delete('jNQXAC9IVRw', 'en');
        $this->assertSame('http://api.test/v1/library/transcripts/youtube/jNQXAC9IVRw?language=en', $this->transport->requests[4]->url);
        $this->assertSame('DELETE', $this->transport->requests[4]->method);
    }

    // ---- batches ------------------------------------------------------

    public function testBatchCreateValidatesSources(): void
    {
        $client = $this->client();
        foreach ([
            [[], 'none given'],
            [['items' => ['a'], 'playlist' => 'PL1'], 'two given'],
            [['playlist' => 'PL1', 'channel' => '@c'], 'two given'],
            [['items' => []], 'empty items'],
        ] as [$args, $label]) {
            try {
                $client->batches->create(...$args);
                $this->fail("expected exception: $label");
            } catch (YouTubeTranscriptException $e) {
                $this->assertSame('INVALID_REQUEST', $e->errorCode, $label);
                $this->assertSame(0, $e->status);
            }
        }
        $this->assertCount(0, $this->transport->requests);
    }

    public function testBatchCreateSendsItemsAsUrlObjects(): void
    {
        $this->transport->push(202, ['batch' => ['id' => 'b1', 'status' => 'pending']]);
        $batch = $this->client()->batches->create(items: ['https://www.youtube.com/watch?v=jNQXAC9IVRw', 'https://youtu.be/9bZkp7q19f0'], language: 'en', name: 'demo');

        $this->assertSame('b1', $batch['id']);
        $this->assertSame([
            'items' => [['url' => 'https://www.youtube.com/watch?v=jNQXAC9IVRw'], ['url' => 'https://youtu.be/9bZkp7q19f0']],
            'language' => 'en',
            'name' => 'demo',
        ], $this->transport->jsonBody(0));
        $this->assertNull($this->transport->requests[0]->header('Idempotency-Key'));
    }

    public function testBatchCreateWithPlaylistAndChannel(): void
    {
        $this->transport->push(202, ['batch' => ['id' => 'b1']])->push(202, ['batch' => ['id' => 'b2']]);
        $this->client()->batches->create(playlist: 'PL123', limit: 10);
        $this->client()->batches->create(channel: '@handle');

        $this->assertSame(['playlist' => 'PL123', 'limit' => 10], $this->transport->jsonBody(0));
        $this->assertSame(['channel' => '@handle'], $this->transport->jsonBody(1));
    }

    public function testBatchGetWaitExportRetryDelete(): void
    {
        $client = $this->client();

        $this->transport->push(200, ['batch' => ['id' => 'b1', 'status' => 'processing'], 'items' => []]);
        $client->batches->get('b1', maxResults: 50, pageToken: 'tok');
        $this->assertSame('http://api.test/v1/batch/b1?maxResults=50&pageToken=tok', $this->transport->requests[0]->url);

        $this->transport
            ->push(200, ['batch' => ['id' => 'b1', 'status' => 'processing']])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '5'])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '5'])
            ->push(429, $this->error('RATE_LIMITED'), ['Retry-After' => '5'])
            ->push(200, ['batch' => ['id' => 'b1', 'status' => 'completed'], 'items' => [['status' => 'success']]]);
        $this->sleeps = [];
        $done = $client->batches->wait('b1', pollInterval: 3.0);
        $this->assertSame('completed', $done['batch']['status']);
        $this->assertSame([3.0, 5.0, 5.0, 5.0], $this->sleeps);

        $this->transport->push(200, "PK\x03\x04binary");
        $zip = $client->batches->export('b1');
        $this->assertSame('PK', substr($zip, 0, 2));
        $this->assertStringEndsWith('/v1/batch/b1/export?format=zip', end($this->transport->requests)->url);

        $this->transport->push(200, 'a,b');
        $client->batches->export('b1', 'zip', 'srt', false);
        $this->assertStringEndsWith('/v1/batch/b1/export?format=zip&files=srt&timestamps=false', end($this->transport->requests)->url);

        $this->transport->push(200, ['batch' => ['id' => 'b1'], 'retried' => 1, 'credits' => 1]);
        $this->assertSame(1, $client->batches->retry('b1')['retried']);
        $this->assertSame('POST', end($this->transport->requests)->method);

        $this->transport->push(200, ['removed' => true]);
        $this->assertTrue($client->batches->delete('b1')['removed']);
        $this->assertStringEndsWith('/v1/library/batches/b1', end($this->transport->requests)->url);
        $this->assertSame('DELETE', end($this->transport->requests)->method);
    }

    public function testBatchWaitReturnsFailedBatch(): void
    {
        $this->transport->push(200, ['batch' => ['id' => 'b1', 'status' => 'failed'], 'items' => []]);
        $this->assertSame('failed', $this->client()->batches->wait('b1')['batch']['status']);
    }

    public function testBatchWaitTimesOut(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->transport->push(200, ['batch' => ['id' => 'b1', 'status' => 'processing']]);
        }
        try {
            $this->client()->batches->wait('b1', timeout: 7.0, pollInterval: 3.0);
            $this->fail('expected exception');
        } catch (YouTubeTranscriptException $e) {
            $this->assertSame('TIMEOUT', $e->errorCode);
            $this->assertSame('b1', $e->details['batchId']);
        }
        $this->assertSame([3.0, 3.0, 1.0], $this->sleeps);
    }

    // ---- account ------------------------------------------------------

    public function testUsage(): void
    {
        $this->transport->push(200, ['credits' => ['balance' => 10, 'available' => 12], 'batch' => ['itemsPerJob' => 500]]);
        $usage = $this->client()->account->usage();
        $this->assertSame(12, $usage['credits']['available']);
        $this->assertSame('http://api.test/v1/usage', $this->transport->requests[0]->url);
    }
}
