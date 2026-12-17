<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\Enums\ScanVerdict;
use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;

/**
 * Test scanner fake: rejects everything (STR-006 fail path — drives the
 * `scanning -> rejected` edge and proves a rejected version can never
 * become ready).
 *
 * @covers STR-006
 */
final class FakeRejectingScanner implements AssetScannerInterface
{
    public function scan(ScanSubject $subject): ScanOutcome
    {
        return new ScanOutcome(
            scanner: 'fake-rejecting',
            verdict: ScanVerdict::REJECTED,
            findings: 'test scanner: signature match on quarantined bytes',
        );
    }
}
