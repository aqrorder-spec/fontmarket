<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\ValueObjects;

use Modules\Asset\Domain\Enums\ScanVerdict;

/**
 * Output of the AssetScannerInterface seam (STR-006).
 *
 * The scanning stage records this outcome as an asset_scan_results row;
 * `rejected` verdicts drive the `scanning -> rejected` fail path so the
 * version can never reach `ready`.
 *
 * `findings` must never contain secrets/tokens/keys (PRD §6.12 log redaction
 * applies to scan output too).
 *
 * @covers STR-006
 */
final class ScanOutcome
{
    public function __construct(
        /** Scanner implementation identifier (e.g. 'noop', 'clamav'). */
        public readonly string $scanner,
        public readonly ScanVerdict $verdict,
        /** Human-readable findings summary (no secrets). */
        public readonly string $findings,
    ) {
    }

    public function passed(): bool
    {
        return $this->verdict === ScanVerdict::PASSED;
    }

    public function verdictValue(): string
    {
        return $this->verdict->value;
    }
}
