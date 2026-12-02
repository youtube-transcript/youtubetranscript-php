<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

final class Transcript
{
    /**
     * @param list<Segment> $segments
     */
    public function __construct(
        public readonly ?string $platform,
        public readonly ?string $externalId,
        public readonly ?string $lang,
        public readonly ?string $origin,
        public readonly ?string $title,
        public readonly ?string $channel,
        public readonly ?int $durationSec,
        public readonly array $segments,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $segments = [];
        foreach (is_array($data['segments'] ?? null) ? $data['segments'] : [] as $segment) {
            if (is_array($segment)) {
                $segments[] = Segment::fromArray($segment);
            }
        }

        return new self(
            self::str($data['platform'] ?? null),
            self::str($data['externalId'] ?? null),
            self::str($data['lang'] ?? null),
            self::str($data['origin'] ?? null),
            self::str($data['title'] ?? null),
            self::str($data['channel'] ?? null),
            isset($data['durationSec']) ? (int) $data['durationSec'] : null,
            $segments,
        );
    }

    private static function str(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
