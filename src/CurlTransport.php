<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

/** Default transport built on ext-curl. */
final class CurlTransport implements Transport
{
    public function send(HttpRequest $request): HttpResponse
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new YouTubeTranscriptException(0, 'NETWORK_ERROR', 'Could not initialise curl.');
        }

        $headers = [];
        foreach ($request->headers as $name => $value) {
            $headers[] = $name . ': ' . $value;
        }

        $responseHeaders = [];
        $timeoutMs = max(1, (int) round($request->timeout * 1000));

        curl_setopt_array($ch, [
            CURLOPT_URL => $request->url,
            CURLOPT_CUSTOMREQUEST => $request->method,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => min($timeoutMs, 30000),
            CURLOPT_ENCODING => '',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                $length = strlen($line);
                $pos = strpos($line, ':');
                if ($pos !== false) {
                    $responseHeaders[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
                } elseif (str_starts_with($line, 'HTTP/')) {
                    // A new status line (redirect or 100-continue block): start over.
                    $responseHeaders = [];
                }
                return $length;
            },
        ]);
        if ($request->body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $request->body);
        }

        $body = curl_exec($ch);
        if ($body === false) {
            $errno = curl_errno($ch);
            $error = curl_error($ch);
            if ($errno === CURLE_OPERATION_TIMEDOUT) {
                throw new YouTubeTranscriptException(
                    0,
                    'TIMEOUT',
                    sprintf('Request timed out after %s seconds.', rtrim(rtrim(number_format($request->timeout, 3, '.', ''), '0'), '.')),
                );
            }
            throw new YouTubeTranscriptException(0, 'NETWORK_ERROR', $error !== '' ? $error : 'Network error.');
        }

        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return new HttpResponse($status, $responseHeaders, (string) $body);
    }
}
