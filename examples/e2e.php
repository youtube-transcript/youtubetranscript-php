<?php

declare(strict_types=1);

/**
 * End-to-end check against a real API.
 *
 *   YTT_API_KEY=ytt_... php examples/e2e.php
 *
 * Prints `ok <step>` per step and exits non-zero on the first failure.
 */

$autoload = __DIR__ . '/../vendor/autoload.php';
if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'YouTubeTranscriptNet\\';
        if (str_starts_with($class, $prefix)) {
            $file = __DIR__ . '/../src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    });
}

use YouTubeTranscriptNet\Client;
use YouTubeTranscriptNet\YouTubeTranscriptException;

function check(bool $condition, string $step, string $detail = ''): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL $step" . ($detail !== '' ? ": $detail" : '') . "\n");
        exit(1);
    }
}

function ok(string $step): void
{
    echo "ok $step\n";
}

/** Run a step; any exception is reported with the step name. */
function step(string $name, callable $fn): void
{
    try {
        $fn($name);
    } catch (YouTubeTranscriptException $e) {
        fwrite(STDERR, sprintf("FAIL %s: %s %d %s (request %s)\n", $name, $e->errorCode, $e->status, $e->getMessage(), $e->requestId ?? '-'));
        exit(1);
    } catch (Throwable $e) {
        fwrite(STDERR, sprintf("FAIL %s: %s: %s\n", $name, $e::class, $e->getMessage()));
        exit(1);
    }
}

$client = new Client();
$zoo = 'https://www.youtube.com/watch?v=jNQXAC9IVRw';

step('1 account.usage', function (string $s) use ($client): void {
    $usage = $client->account->usage();
    $available = $usage['credits']['available'] ?? null;
    check(is_int($available) || is_float($available), $s, 'credits.available is not a number');
    ok($s);
});

step('2 transcripts.info', function (string $s) use ($client, $zoo): void {
    $info = $client->transcripts->info($zoo);
    check(is_string($info['title'] ?? null) && $info['title'] !== '', $s, 'title is empty');
    ok($s);
});

step('3 transcripts.get json', function (string $s) use ($client): void {
    $result = $client->transcripts->get('jNQXAC9IVRw');
    check($result->status === 'success', $s, 'status is ' . $result->status);
    check($result->transcript !== null && $result->transcript->segments !== [], $s, 'no segments');
    check($result->transcript->segments[0]->start !== null, $s, 'first segment has no start');
    ok($s);
});

step('4 transcripts.get text', function (string $s) use ($client): void {
    $result = $client->transcripts->get('https://youtu.be/jNQXAC9IVRw', format: 'text');
    check($result->text !== null && $result->text !== '', $s, 'text is empty');
    ok($s);
});

step('5 transcripts.download', function (string $s) use ($client): void {
    $srt = $client->transcripts->download('jNQXAC9IVRw', 'srt');
    check(str_contains($srt, '-->'), $s, 'srt has no -->');
    $vtt = $client->transcripts->download('jNQXAC9IVRw', 'vtt');
    check(str_starts_with($vtt, 'WEBVTT'), $s, 'vtt does not start with WEBVTT');
    ok($s);
});

step('6 transcripts.list', function (string $s) use ($client): void {
    $page = $client->transcripts->list(pageSize: 5);
    check(is_array($page['transcripts'] ?? null) && array_is_list($page['transcripts']), $s, 'transcripts is not an array');
    check(($page['total'] ?? 0) >= 1, $s, 'total < 1');
    ok($s);
});

step('7 batches create/wait/export/delete', function (string $s) use ($client, $zoo): void {
    $batch = $client->batches->create(items: [$zoo, 'https://youtu.be/9bZkp7q19f0']);
    check(is_string($batch['id'] ?? null) && $batch['id'] !== '', $s, 'batch has no id');
    $id = $batch['id'];
    try {
        $done = $client->batches->wait($id);
        check(($done['batch']['status'] ?? null) === 'completed', $s, 'status is ' . ($done['batch']['status'] ?? 'null'));
        $zip = $client->batches->export($id);
        check(str_starts_with($zip, 'PK'), $s, 'export does not start with PK');
    } finally {
        $deleted = $client->batches->delete($id);
    }
    check(($deleted['removed'] ?? false) === true, $s, 'delete did not return removed: true');
    ok($s);
});

step('8 errors', function (string $s) use ($client): void {
    try {
        $client->transcripts->get('https://www.youtube.com/watch?v=xxxxxxxxxxx');
        check(false, $s, 'invalid video did not throw');
    } catch (YouTubeTranscriptException $e) {
        check($e->errorCode === 'INVALID_VIDEO', $s, 'code is ' . $e->errorCode);
        check($e->status === 400, $s, 'status is ' . $e->status);
        check($e->requestId !== null && $e->requestId !== '', $s, 'requestId is empty');
    }

    $bad = new Client(apiKey: 'ytt_' . str_repeat('A', 43));
    try {
        $bad->account->usage();
        check(false, $s, 'bad key did not throw');
    } catch (YouTubeTranscriptException $e) {
        check($e->errorCode === 'INVALID_API_KEY', $s, 'code is ' . $e->errorCode);
        check($e->status === 401, $s, 'status is ' . $e->status);
    }
    ok($s);
});

step('9 missing key', function (string $s): void {
    putenv('YTT_API_KEY');
    unset($_ENV['YTT_API_KEY'], $_SERVER['YTT_API_KEY']);
    try {
        new Client();
        check(false, $s, 'constructor did not throw');
    } catch (YouTubeTranscriptException $e) {
        check($e->errorCode === 'API_KEY_REQUIRED', $s, 'code is ' . $e->errorCode);
    }
    ok($s);
});

echo "all steps passed\n";
