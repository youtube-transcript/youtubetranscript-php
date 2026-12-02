<?php

declare(strict_types=1);

namespace YouTubeTranscriptNet;

/** A transcript still being made (`status` is pending, processing or failed). */
final class Job
{
    /**
     * @param array<string, mixed>|null $error `{code, message}` when the job failed.
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $status,
        public readonly string $jobId,
        public readonly ?string $stage,
        public readonly ?array $error,
        public readonly array $raw,
    ) {
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        return new self(
            (string) ($data['status'] ?? ''),
            (string) ($data['jobId'] ?? ''),
            isset($data['stage']) ? (string) $data['stage'] : null,
            is_array($data['error'] ?? null) ? $data['error'] : null,
            $data,
        );
    }
}
