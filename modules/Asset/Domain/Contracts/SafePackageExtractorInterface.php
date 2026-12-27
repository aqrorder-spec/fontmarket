<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

/**
 * S3-M13-B (the re-audit work order §6.2): the SAFE package extraction
 * seam — a SEPARATE abstraction, deliberately never merged with the
 * M05 SafePackageInspector (validation and extraction stay
 * independently testable surfaces).
 *
 * The contract: extractFontFiles() extracts ONLY the allowlisted font
 * files from the archive into a FRESH unique per-job workspace, hands
 * the ExtractedFontFile list to the consumer, and ALWAYS removes the
 * workspace afterwards — success, refusal, and every failure path
 * (the callback shape makes the finally-cleanup structural).
 *
 * Every unsafe condition (traversal, absolute, symlink, nested
 * archive, count/size/ratio bombs, duplicate normalized paths, CRC
 * corruption, extension/content magic mismatch, a symlinked workspace
 * base) rejects the WHOLE archive with the typed
 * UnsafePackageException — fail-closed, never a partial extraction.
 *
 * @covers S3-M13
 */
interface SafePackageExtractorInterface
{
    /**
     * @param callable(list<\Modules\Asset\Domain\Entities\ExtractedFontFile>): mixed $consumer
     *        receives the extracted font files (deterministic
     *        name-sorted order) while the workspace is alive
     *
     * @throws \Modules\Asset\Domain\Exceptions\UnsafePackageException any unsafe/oversized/colliding condition
     */
    public function extractFontFiles(string $archiveLocalPath, callable $consumer): mixed;
}
