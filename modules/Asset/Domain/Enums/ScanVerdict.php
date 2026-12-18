<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Enums;

/**
 * Inspection verdict recorded on asset_scan_results (STR-006).
 *
 * The AssetScannerInterface seam produces this verdict during the
 * `scanning` machine stage; `rejected` drives the `scanning -> rejected`
 * fail path so an asset that failed inspection can never become ready.
 *
 * @covers STR-006
 */
enum ScanVerdict: string
{
    /** Inspection passed; the version may move on to `validated`. */
    case PASSED = 'passed';

    /** Inspection rejected the object; the version moves to `rejected`. */
    case REJECTED = 'rejected';

    /**
     * @return list<string> All case values (validation allowlist input).
     */
    public static function caseValues(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
