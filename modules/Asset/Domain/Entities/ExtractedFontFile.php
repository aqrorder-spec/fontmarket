<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Entities;

/**
 * S3-M13-B: one safely-extracted font file — the ORIGINAL archive
 * name (as canonicalized), the ABSOLUTE workspace path (alive only
 * inside the consumer callback), and the byte count (the verified
 * uncompressed size).
 *
 * @covers S3-M13
 */
final class ExtractedFontFile
{
    public function __construct(
        public readonly string $originalName,
        public readonly string $workspacePath,
        public readonly int $sizeBytes,
    ) {
    }
}
