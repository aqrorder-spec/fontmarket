<?php

declare(strict_types=1);

namespace Modules\Asset\Domain\Contracts;

use Modules\Asset\Infrastructure\Preview\ToolchainUnavailable;

/**
 * The pinned font toolchain seam (S3-M06 / AST-S3-09).
 *
 * "Select/pin maintained font toolchain and license" is an OWNER
 * decision (the work order §5 S3-M06): the default implementation
 * (Infrastructure\Preview\Woff2SubsetToolchain) probes a configured
 * binary and throws ToolchainUnavailable when none is pinned — the
 * pipeline then records preview-unavailable (NEVER a master failure).
 *
 * The contract: read the MASTER read-only from its local path, write
 * the WOFF2 subset to the target path. Any output the deep gate
 * rejects is the toolchain's failure, not the master's.
 *
 * @covers S3-M06
 */
interface FontToolchainInterface
{
    /**
     * Generate the WOFF2 preview subset.
     *
     * @param string $masterLocalPath read-only master materialization (the S3-M03 bounded seam)
     * @param string $targetPath     the caller-owned temp output path
     *
     * @throws ToolchainUnavailable the pinned toolchain is not configured
     * @throws \RuntimeException    the toolchain failed mid-subset
     */
    public function generateWoff2Subset(string $masterLocalPath, string $targetPath): void;
}
