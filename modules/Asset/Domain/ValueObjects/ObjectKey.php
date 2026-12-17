<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

use Common\Identity\OpaqueId;
use Modules\Asset\Domain\Enums\AssetVisibility;

/**
 * Server-generated storage object key (STR-002, PRD §14.1 L5).
 *
 * Shape: "<visibility-root>/<opaque-id>.<extension>"
 *
 * INVARIANTS:
 *   1. The opaque segment is ALWAYS created server-side via
 *      Common\Identity\OpaqueId — client filenames NEVER become part of a
 *      final object key (STR-002 acceptance).
 *   2. The extension is a normalized lowercase alphanumeric token derived
 *      from validated input (never raw client input beyond the first dot).
 *   3. Keys are immutable once a version is `ready` (STR-007): the only
 *      constructor that may REPLACE a version's key is promote(), and it is
 *      restricted to pre-ready states (see AssetVersion::promoteKey).
 *
 * @covers STR-002 STR-007
 */
final class ObjectKey
{
    private function __construct(public readonly string $value)
    {
        if (preg_match('#^[a-z0-9-]+/[0-9A-Za-z]{22}\.[a-z0-9]{1,8}$#', $value) !== 1) {
            throw new \InvalidArgumentException(sprintf('Malformed object key "%s".', $value));
        }
    }

    /**
     * Quarantine/staging key for freshly received bytes (server-generated,
     * extension normalized but NOT yet content-verified — content checks run
     * in the validated stage; STR-004).
     */
    public static function forStaging(OpaqueId $id, string $extension): self
    {
        return new self($id->objectKey(AssetVisibility::QUARANTINE_STAGING->pathRoot(), $extension));
    }

    /**
     * Final class key minted at promotion (server-generated, extension from
     * the content-validated format list; STR-002/STR-007).
     */
    public static function forFinal(AssetVisibility $finalClass, OpaqueId $id, string $extension): self
    {
        if (! $finalClass->isFinalClass()) {
            throw new \InvalidArgumentException('Final object keys cannot use the quarantine-staging root.');
        }

        return new self($id->objectKey($finalClass->pathRoot(), $extension));
    }

    /** Rehydrate from a stored key (repository seam). */
    public static function fromString(string $value): self
    {
        return new self($value);
    }

    /** Visibility root segment (first path segment). */
    public function root(): string
    {
        return explode('/', $this->value, 2)[0];
    }

    /** Normalized extension token (segment after the opaque id). */
    public function extension(): string
    {
        return substr($this->value, (int) strrpos($this->value, '.') + 1);
    }

    /** True when this key sits in the quarantine/staging root. */
    public function isQuarantined(): bool
    {
        return $this->root() === AssetVisibility::QUARANTINE_STAGING->pathRoot();
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
