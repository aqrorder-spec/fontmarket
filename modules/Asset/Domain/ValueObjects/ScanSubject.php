<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

/**
 * Input handed to the AssetScannerInterface seam (STR-006): the
 * quarantined object's server-held coordinates.
 *
 * The scanner never receives client-supplied URLs or filenames — only the
 * server-generated object key and the staged bytes' local path/facts.
 *
 * @covers STR-006
 */
final class ScanSubject
{
    public function __construct(
        /** Absolute local path of the quarantined bytes (staging root). */
        public readonly string $stagingPath,
        /** Server-generated object key of the quarantined version. */
        public readonly string $objectKey,
        public readonly ?string $checksumSha256,
        public readonly ?int $sizeBytes,
        public readonly ?string $contentType,
    ) {
    }
}
