<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Adapters\Scanning;

use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;

/**
 * No-op inspection engine (STR-006 plug point; MVP default).
 *
 * Marks every scan as PASSED without inspecting bytes. REAL anti-malware
 * inspection is owner-deployed at this seam — bind an adapter backed by
 * ClamAV/a vendor daemon in Config\Services::assetScanner before public
 * operation (NEEDS_REVIEW; STR-006 requires inspection before readiness,
 * and this no-op fulfills the machine shape but NOT the inspection
 * substance).
 *
 * The findings text stays honest about being a no-op so audit trails and
 * the upload-area UI never mislead an operator into believing AV ran.
 *
 * @covers STR-006
 */
final class NoopAssetScanner implements AssetScannerInterface
{
    public function scan(ScanSubject $subject): ScanOutcome
    {
        return new ScanOutcome(
            scanner: 'noop',
            verdict: ScanVerdict::PASSED,
            findings: 'no-op scanner: bytes were not inspected — real AV is owner-deployed at this seam (STR-006 NEEDS_REVIEW).',
        );
    }
}
