<?php

declare(strict_types=1);

namespace Modules\Asset\Infrastructure\Preview;

use RuntimeException;

/**
 * The pinned WOFF2 toolchain is not configured (S3-M06): the pipeline
 * records preview-unavailable — NEVER a master failure ("Preview
 * generation failure → Preview unavailable; master remains safe").
 *
 * @covers S3-M06
 */
final class ToolchainUnavailable extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self('the pinned WOFF2 toolchain binary is not configured');
    }

    public static function binaryMissing(string $binary): self
    {
        return new self(sprintf('the pinned WOFF2 toolchain binary "%s" is not executable', $binary));
    }
}
