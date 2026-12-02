<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

/** A finished transcript (`status` is always `success`). */
final class TranscriptResult
{
    /**
     * @param array<string, mixed>|null $metadata
     * @param array<string, mixed> $raw The full decoded JSON body, including fields not modelled here.
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $jobId,
        public readonly ?string $language,
        public readonly ?string $format,
        public readonly ?bool $cached,
        public readonly ?int $lengthSeconds,
        public readonly ?string $lengthText,
        public readonly ?Transcript $transcript,
        public readonly ?string $text,
        public readonly ?array $metadata,
        public readonly array $raw,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['status'] ?? 'success'),
            isset($data['jobId']) ? (string) $data['jobId'] : null,
            isset($data['language']) ? (string) $data['language'] : null,
            isset($data['format']) ? (string) $data['format'] : null,
            isset($data['cached']) ? (bool) $data['cached'] : null,
            isset($data['lengthSeconds']) ? (int) $data['lengthSeconds'] : null,
            isset($data['lengthText']) ? (string) $data['lengthText'] : null,
            is_array($data['transcript'] ?? null) ? Transcript::fromArray($data['transcript']) : null,
            isset($data['text']) ? (string) $data['text'] : null,
            is_array($data['metadata'] ?? null) ? $data['metadata'] : null,
            $data,
        );
    }
}
