<?php

declare(strict_types=1);

namespace Modules\Asset\Application\DTO;

/**
 * Result DTO of the EntitlementQueryInterface seam (STR-008/STR-009).
 *
 * Read-only facts for the download authorization decision; `reason` is a
 * machine-ish token (e.g. 'no_entitlement', 'expired', 'limit_reached')
 * suitable for recording (STR-009 minimum data) — NOT for the buyer UI,
 * which should show a stable, non-leaky message.
 *
 * @covers STR-008 STR-009
 */
final readonly class DownloadDecision
{
    public function __construct(
        public readonly bool $allowed,
        public readonly ?int $entitlementId,
        /** Machine-readable denial reason token when not allowed. */
        public readonly ?string $reason,
        /** Remaining download grants under the current policy (null = uncounted). */
        public readonly ?int $grantsRemaining,
    ) {
    }

    public static function granted(int $entitlementId, ?int $grantsRemaining): self
    {
        return new self(true, $entitlementId, null, $grantsRemaining);
    }

    public static function denied(string $reason): self
    {
        return new self(false, null, $reason, null);
    }
}
