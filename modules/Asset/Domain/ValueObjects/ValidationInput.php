<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

/**
 * Input handed to the AssetValidatorInterface seam (STR-004).
 *
 * Carries the staged object's BYTES (the use case read them from the
 * storage adapter) plus everything the client DECLARED (size, checksum,
 * content type, extension). The validator measures the real bytes
 * (size, checksum, magic bytes) and compares against the declarations.
 *
 * Bytes-in-memory (not a path) keeps the validator portable across
 * adapters; the scanner seam (path-oriented AV engines) instead receives a
 * locally materialized file path via StorageAdapterInterface.
 *
 * @covers STR-004
 */
final class ValidationInput
{
    public function __construct(
        /** Staged bytes exactly as received (quarantine material). */
        public readonly string $bytes,
        /** Client-declared size in bytes (null = not declared). */
        public readonly ?int $declaredSizeBytes,
        /** Client-declared SHA-256 hex checksum (null = not declared). */
        public readonly ?string $declaredChecksum,
        /** Client-declared MIME content type (null = not declared). */
        public readonly ?string $declaredContentType,
        /** Sanitized lowercase extension derived from the client filename. */
        public readonly string $extension,
    ) {
    }
}
