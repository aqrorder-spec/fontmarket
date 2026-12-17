<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;

/**
 * Scanning/inspection seam (STR-006): pluggable AV/inspection engine.
 *
 * Runs during the `scanning` machine stage over the quarantined bytes:
 *   verdict passed  -> version advances to `validated`
 *   verdict rejected-> version moves to `rejected` (scanning -> rejected
 *                     fail path, PRD §6.8) and can never reach ready
 *
 * Default implementation: Infrastructure\Adapters\Scanning\NoopAssetScanner
 * — a NO-OP that marks the scan passed. REAL anti-malware inspection is
 * owner-deployed at this seam (NEEDS_REVIEW: bind a ClamAV/vendor-backed
 * adapter in the owner environment; the MVP Noop default must be replaced
 * before public operation per STR-006 "scanning/inspection sebelum file
 * siap").
 *
 * Findings text must never contain secrets/tokens/keys/presigned URLs
 * (PRD §6.12 redaction rule).
 *
 * @covers STR-006
 */
interface AssetScannerInterface
{
    /**
     * Inspect the quarantined object described by the scan subject
     * (server-held coordinates only — never client URLs).
     */
    public function scan(ScanSubject $subject): ScanOutcome;
}
