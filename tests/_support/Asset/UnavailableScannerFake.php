<?php

declare(strict_types=1);

namespace Tests\Support\Asset;

use Modules\Asset\Domain\Contracts\AssetScannerInterface;
use Modules\Asset\Domain\ValueObjects\ScanOutcome;
use Modules\Asset\Domain\ValueObjects\ScanSubject;
use Modules\Asset\Infrastructure\Adapters\Scanning\ScannerUnavailable;

/**
 * Test scanner double: the AV ENGINE IS UNAVAILABLE (clamd down /
 * timeout) — throws ScannerUnavailable exactly like the real Clamd
 * adapter (ADR-0023 fail-closed policy lane).
 *
 * @covers STR-006
 */
final class UnavailableScannerFake implements AssetScannerInterface
{
    public function scan(ScanSubject $subject): ScanOutcome
    {
        throw ScannerUnavailable::unreachable('test double: engine down');
    }
}
