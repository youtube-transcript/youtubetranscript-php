<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

final class Segment
{
    public function __construct(
        public readonly string $text,
        public readonly ?float $start,
        public readonly ?float $duration,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['text'] ?? ''),
            isset($data['start']) ? (float) $data['start'] : null,
            isset($data['duration']) ? (float) $data['duration'] : null,
        );
    }
}
