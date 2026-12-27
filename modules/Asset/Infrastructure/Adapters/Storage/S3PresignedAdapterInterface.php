<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Storage;

/**
 * S3 presigned-upload/download seam (STR-003 SHOULD).
 *
 * FROZEN SHAPE, owner-implemented: an AWS-SDK-backed adapter (SigV4)
 * implements this interface at deploy time — NO AWS SDK dependency is
 * added in this branch (hard rule: no composer.json changes). The
 * placeholder S3SigV4UnavailableAdapter below carries the contract.
 *
 * STR-003 acceptance criteria the future implementation must meet:
 *   - Upload URLs bounded to EXACTLY the required object key, method,
 *     content-type header, and TTL ("Upload URL dibatasi pada
 *     object/method/header/TTL yang diperlukan");
 *   - keys remain server-minted OpaqueId values (STR-002) — the presigned
 *     PUT target is the server-chosen staging key, never a client path;
 *   - download presigns use the shortest workable TTL and are recorded
 *     (grants/limits are application-layer — PRD §6.8 cautions).
 *
 * STR-005 (multipart for large files) is the same seam's concern: real
 * multipart initiation/abort + lifecycle cleanup of incomplete uploads
 * land with the S3 implementation (NEEDS_REVIEW).
 *
 * @covers STR-003 STR-005
 */
interface S3PresignedAdapterInterface extends StorageAdapterInterface
{
    /**
     * Presigned PUT (upload) URL for the server-minted staging key, scoped
     * to the given content type + TTL. Implementations MUST also surface
     * the required signed headers so the client can comply.
     *
     * @return array{url: string, expires_at: string, required_headers: array<string, string>}
     */
    public function presignUpload(string $objectKey, string $contentType, int $ttlSeconds): array;

    /**
     * Presigned GET (download) URL for a final key with a short TTL
     * (STR-008 posture; see EntitlementQueryInterface cautions).
     *
     * S3-M08 (AST-S3-08): the optional $responseOverrides map carries the
     * S3 response-* query parameters (e.g. response-content-disposition /
     * response-content-type / response-cache-control) — every override is
     * part of the SIGNED canonical query (tampering flips the signature).
     * The options-less call stays byte-identical to the frozen form.
     *
     * @param array<string, string>|null $responseOverrides lowercase param name => value
     *
     * @return array{url: string, expires_at: string}
     */
    public function presignDownload(string $objectKey, int $ttlSeconds, ?array $responseOverrides = null): array;
}
