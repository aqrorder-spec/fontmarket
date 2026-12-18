<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

/**
 * Output of the AssetValidatorInterface seam (STR-004).
 *
 * On pass: carries the MEASURED facts (checksum, size, detected content
 * type/extension) the use case persists onto the asset_versions row
 * (PRD §12.1: keep object key, content type, checksum, size in the DB).
 * On fail: carries the violation list; the caller moves the version to
 * `rejected` (never publishable — STR-004 acceptance).
 *
 * @covers STR-004
 */
final class ValidationResult
{
    /**
     * @param list<string> $violations human-readable rule failures
     */
    private function __construct(
        public readonly bool $passed,
        public readonly array $violations,
        public readonly ?string $checksumSha256,
        public readonly ?int $sizeBytes,
        public readonly ?string $contentType,
        public readonly ?string $extension,
    ) {
    }

    /**
     * Passing result with measured facts.
     */
    public static function pass(
        string $checksumSha256,
        int $sizeBytes,
        string $contentType,
        string $extension,
    ): self {
        return new self(true, [], $checksumSha256, $sizeBytes, $contentType, $extension);
    }

    /**
     * Failing result with the rule violations (facts stay null — the caller
     * only needs the reasons to record).
     *
     * @param list<string> $violations
     */
    public static function fail(array $violations): self
    {
        return new self(false, $violations, null, null, null, null);
    }
}
