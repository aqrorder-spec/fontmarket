<?php

declare(strict_types=1);

namespace Modules\Asset\Application\DTO;

/**
 * Presigned direct-upload capability (S3-M02; AST-S3-01/AST-S3-04) — the
 * short-TTL bearer credential the browser uses to PUT the file bytes
 * DIRECTLY to storage, bypassing the PHP application memory.
 *
 * Bound at issuance to EXACTLY: the session's SERVER-MINTED staging key
 * (never a client path), the PUT method, the octet-stream content-type
 * contract, and an expiry capped by the session's own TTL window.
 *
 * REDACTION (AST-DC-07 posture): the URL lives ONLY in the JSON response
 * handed to the creator — never a DB column, never session flashdata,
 * never a log line. toArray() is the exact response shape.
 *
 * @covers S3-M02
 */
final class UploadCapability
{
    public const MODE_PRESIGNED = 'presigned';

    /**
     * @param array<string, string> $requiredHeaders
     */
    private function __construct(
        public readonly int $sessionId,
        public readonly string $mode,
        public readonly string $method,
        public readonly string $url,
        public readonly string $expiresAt,
        public readonly array $requiredHeaders,
        public readonly int $maxBytes,
        public readonly string $checksumAlgorithm,
    ) {
    }

    /**
     * @param array{url: string, expires_at: string, required_headers: array<string, string>} $presigned
     */
    public static function forSession(int $sessionId, array $presigned, int $maxBytes): self
    {
        return new self(
            sessionId: $sessionId,
            mode: self::MODE_PRESIGNED,
            method: 'PUT',
            url: (string) $presigned['url'],
            expiresAt: (string) $presigned['expires_at'],
            requiredHeaders: $presigned['required_headers'] ?? [],
            maxBytes: $maxBytes,
            checksumAlgorithm: 'SHA256',
        );
    }

    /**
     * The response shape (the work order's illustrative JSON, adapted to
     * the app's conventions).
     *
     * @return array{mode: string, session_id: int, upload: array{method: string, url: string, expires_at: string, required_headers: array<string, string>}, constraints: array{max_bytes: int, checksum_algorithm: string}}
     */
    public function toArray(): array
    {
        return [
            'mode'       => $this->mode,
            'session_id' => $this->sessionId,
            'upload'     => [
                'method'           => $this->method,
                'url'              => $this->url,
                'expires_at'       => $this->expiresAt,
                'required_headers' => $this->requiredHeaders,
            ],
            'constraints' => [
                'max_bytes'          => $this->maxBytes,
                'checksum_algorithm' => $this->checksumAlgorithm,
            ],
        ];
    }
}
