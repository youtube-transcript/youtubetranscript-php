<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet\Resources;

use YouTubeTranscriptNet\Client;

final class Account
{
    public function __construct(private readonly Client $client)
    {
    }

    /**
     * Credits and limits: `GET /v1/usage`.
     *
     * @return array<string, mixed> `{credits{balance, freeToday{limit, used, remaining, resetsAt}, available, hasPurchased}, batch{itemsPerJob}, limits{...}}`
     */
    public function usage(): array
    {
        return $this->client->decode($this->client->request('GET', '/v1/usage', retry: true));
    }
}
