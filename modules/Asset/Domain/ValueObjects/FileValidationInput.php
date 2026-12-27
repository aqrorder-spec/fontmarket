<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

/**
 * Input handed to the AssetValidatorInterface PATH lanes (S3-M03,
 * AST-S3-06): the staged object's LOCAL FILE plus everything the client
 * DECLARED (size, checksum, content type, extension).
 *
 * The validator measures the real bytes from the PATH — filesize()
 * stats, hash_file() streams the checksum, a bounded prefix probe reads
 * the magic bytes — so no whole-object string ever materializes in the
 * request worker (the bytes-lane ValidationInput stays for the paths
 * where the bytes are ALREADY in memory, e.g. the proxied multipart
 * upload).
 *
 * @covers STR-004 (S3-M03 file lanes)
 */
final class FileValidationInput
{
    public function __construct(
        /** Absolute local path of the staged object's materialized bytes. */
        public readonly string $localPath,
        /** Client-declared size in bytes (null = not declared). */
        public readonly ?int $declaredSizeBytes,
        /** Client-declared SHA-256 hex checksum (null = not declared). */
        public readonly ?string $declaredChecksum,
        /** Client-declared MIME content type (null = not declared). */
        public readonly ?string $declaredContentType,
        /** Sanitized lowercase extension derived from the object key. */
        public readonly string $extension,
    ) {
    }
}
